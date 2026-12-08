<?php

namespace Tests\Feature;

use App\Jobs\ProcessPandadocWebhookJob;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\ContractAmendment;
use App\Models\Events;
use App\Models\User;
use App\Services\ContractCompletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\WebhookClient\Models\WebhookCall;
use Tests\Concerns\BuildsContractSendFixtures;
use Tests\TestCase;

class SignedContractAmendmentTest extends TestCase
{
    use RefreshDatabase;
    use BuildsContractSendFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContractSending();
    }

    /**
     * A booking whose contract the client signed: $5,000, 50% deposit, one
     * performance 7:00 PM – 11:00 PM.
     *
     * @return array{0: User, 1: Bands, 2: Bookings, 3: Events, 4: Contacts}
     */
    private function signedBooking(): array
    {
        [$user, $band, $booking] = $this->makeSendableBooking();

        $booking->update([
            'status'        => 'confirmed',
            'price'         => 5000,
            'deposit_type'  => 'percent',
            'deposit_value' => 50,
        ]);
        $booking->contract->update([
            'status'      => 'completed',
            'envelope_id' => 'original-envelope',
            'asset_url'   => '/band/original_signed.pdf',
        ]);

        $event = Events::factory()->create([
            'eventable_type' => Bookings::class,
            'eventable_id'   => $booking->id,
            'title'          => 'Reception',
            'date'           => '2027-06-12',
            'start_time'     => '19:00',
            'end_time'       => '23:00',
            'value'          => 5000,
        ]);

        $contact = $this->attachContact($booking, 'Bride Person', true);

        return [$user, $band, $booking->fresh(), $event, $contact];
    }

    private function postWeb(User $user, Bands $band, Bookings $booking, array $payload): TestResponse
    {
        return $this->actingAs($user)
            ->from("/bands/{$band->id}/booking/{$booking->id}/contract")
            ->post(route('Store Contract Amendment', ['band' => $band, 'booking' => $booking]), $payload);
    }

    private function sentAmendment(Bookings $booking, Events $event, string $envelope = 'amend-envelope', int $number = 1): ContractAmendment
    {
        return ContractAmendment::create([
            'booking_id'  => $booking->id,
            'contract_id' => $booking->contract->id,
            'number'      => $number,
            'status'      => ContractAmendment::STATUS_SENT,
            'envelope_id' => $envelope,
            'asset_url'   => '/band/amendment_1.pdf',
            'changeset'   => [
                'price'  => ['from' => '5000.00', 'to' => '5500.00'],
                'events' => [[
                    'id'         => $event->id,
                    'title'      => 'Reception',
                    'date'       => '2027-06-12',
                    'start_time' => null,
                    'end_time'   => ['from' => '23:00', 'to' => '23:30'],
                ]],
            ],
        ]);
    }

    private function fakeSignedPandaDoc(): void
    {
        // Replace the fixture's "draft" stub with a signed document.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'api.pandadoc.com/public/v1/documents/*/download' => Http::response('SIGNED-PDF', 200),
            'api.pandadoc.com/public/v1/documents/*' => Http::response(['status' => 'document.completed'], 200),
        ]);
    }

    public function test_sends_amendment_for_a_signed_contract_without_changing_the_booking_yet(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();

        $this->postWeb($user, $band, $booking, [
            'price'      => 5500,
            'events'     => [['id' => $event->id, 'end_time' => '23:30']],
            'note'       => 'Band plays an extra 30 minutes.',
            'signer_ids' => [$contact->id],
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('successMessage');

        $amendment = $booking->contractAmendments()->first();
        $this->assertNotNull($amendment);
        $this->assertSame(1, $amendment->number);
        $this->assertSame('sent', $amendment->status);
        $this->assertSame('fake-pandadoc-id', $amendment->envelope_id);
        $this->assertEquals(['from' => '5000.00', 'to' => '5500.00'], $amendment->changeset['price']);
        $this->assertEquals(['from' => '23:00', 'to' => '23:30'], $amendment->changeset['events'][0]['end_time']);
        $this->assertNull($amendment->changeset['events'][0]['start_time']);
        Storage::disk('s3')->assertExists($amendment->getFilePath());

        $html = $this->renderedContractHtml[0];
        $this->assertStringContainsString('Amendment No. 1', $html);
        $this->assertStringContainsString('7:00 PM – 11:00 PM', $html);
        $this->assertStringContainsString('7:00 PM – 11:30 PM', $html);
        $this->assertStringContainsString('4 hours → 4.5 hours', $html);
        $this->assertStringContainsString('$5,500.00', $html);
        $this->assertStringContainsString('$2,500.00', $html); // deposit unchanged
        $this->assertStringContainsString('Band plays an extra 30 minutes.', $html);
        $this->assertSame(1, substr_count($html, '{signature:signer1'));

        $recipients = $this->pandaDocRecipients();
        $this->assertSame('signer1', $recipients->firstWhere('email', $contact->email)['role']);

        // Nothing is applied until the client signs.
        $this->assertSame('5000.00', $booking->fresh()->price);
        $this->assertSame('23:00', $event->fresh()->end_time->format('H:i'));
        $this->assertSame('completed', $booking->fresh()->contract->status);
    }

    public function test_unsigned_contract_cannot_be_amended_this_way(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $booking->contract->update(['status' => 'sent']);

        $this->postWeb($user, $band, $booking, [
            'price'      => 5500,
            'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Cannot amend');

        $this->assertSame(0, ContractAmendment::count());
    }

    public function test_amendment_that_changes_nothing_is_rejected(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();

        $this->postWeb($user, $band, $booking, [
            'price'      => 5000,
            'events'     => [['id' => $event->id, 'end_time' => '23:00']],
            'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Cannot amend');

        $this->assertSame(0, ContractAmendment::count());
    }

    public function test_only_one_amendment_can_be_out_for_signature(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $this->sentAmendment($booking, $event);

        $this->postWeb($user, $band, $booking, [
            'price'      => 6000,
            'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Cannot amend');

        $this->assertSame(1, ContractAmendment::count());
    }

    public function test_event_from_another_booking_is_rejected(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $otherEvent = Events::factory()->create(['start_time' => '18:00', 'end_time' => '22:00']);

        $this->postWeb($user, $band, $booking, [
            'events'     => [['id' => $otherEvent->id, 'end_time' => '23:00']],
            'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Cannot amend');

        $this->assertSame('22:00', $otherEvent->fresh()->end_time->format('H:i'));
    }

    public function test_failed_send_leaves_no_amendment_behind(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['api.pandadoc.com/*' => Http::response(['detail' => 'boom'], 500)]);

        $this->postWeb($user, $band, $booking, [
            'price'      => 5500,
            'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Amendment failed');

        $this->assertSame(0, ContractAmendment::count());
    }

    public function test_signed_amendment_is_applied_to_the_booking_via_webhook(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $this->fakeSignedPandaDoc();

        $webhookCall = WebhookCall::create([
            'name'    => 'pandadoc',
            'url'     => 'https://tts.band/webhooks/pandadoc',
            'payload' => [[
                'event' => 'document_state_changed',
                'data'  => ['id' => 'amend-envelope', 'status' => 'document.completed'],
            ]],
        ]);

        (new ProcessPandadocWebhookJob($webhookCall))->handle();

        $amendment->refresh();
        $this->assertSame('completed', $amendment->status);
        $this->assertNotNull($amendment->signed_at);
        $this->assertStringContainsString('_signed_amendment_1_', $amendment->asset_url);

        $booking->refresh();
        $this->assertSame('5500.00', $booking->price);
        // The signed deposit ($2,500 = 50% of the old price) stays put.
        $this->assertSame('amount', $booking->deposit_type);
        $this->assertSame('2500.00', $booking->expected_deposit_amount);
        // The original contract is untouched.
        $this->assertSame('/band/original_signed.pdf', $booking->contract->asset_url);
        $this->assertSame('confirmed', $booking->status);

        $event->refresh();
        $this->assertSame('19:00', $event->start_time->format('H:i'));
        $this->assertSame('23:30', $event->end_time->format('H:i'));
        $this->assertSame('5500.00', $event->value);
    }

    public function test_completion_is_applied_only_once(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $this->fakeSignedPandaDoc();

        $service = app(ContractCompletionService::class);
        $service->markAmendmentCompleted($amendment);
        $service->markAmendmentCompleted($amendment->fresh());
        $service->markAmendmentCompleted($amendment); // stale instance still says "sent"

        $this->assertSame('5500.00', $booking->fresh()->price);
        $this->assertSame('5500.00', $event->fresh()->value);
    }

    public function test_price_change_on_multi_event_booking_goes_to_the_changed_event(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $event->update(['value' => 3000]);
        $other = Events::factory()->create([
            'eventable_type' => Bookings::class,
            'eventable_id'   => $booking->id,
            'start_time'     => '12:00',
            'end_time'       => '14:00',
            'value'          => 2000,
        ]);
        $amendment = $this->sentAmendment($booking, $event);
        $this->fakeSignedPandaDoc();

        app(ContractCompletionService::class)->markAmendmentCompleted($amendment);

        $this->assertSame('3500.00', $event->fresh()->value);
        $this->assertSame('2000.00', $other->fresh()->value);
    }

    public function test_daily_poller_completes_a_signed_amendment(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $this->fakeSignedPandaDoc();

        $this->artisan('contracts:check-signed')->assertSuccessful();

        $this->assertSame('completed', $amendment->fresh()->status);
        $this->assertSame('5500.00', $booking->fresh()->price);
    }

    public function test_cancel_voids_an_unsigned_amendment_and_allows_a_new_one(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);

        $this->actingAs($user)
            ->from("/bands/{$band->id}/booking/{$booking->id}/contract")
            ->post(route('Cancel Contract Amendment', [
                'band' => $band, 'booking' => $booking, 'contractAmendment' => $amendment,
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();

        Http::assertSent(fn ($req) => $req->method() === 'PATCH'
            && $req->url() === 'https://api.pandadoc.com/public/v1/documents/amend-envelope/status');
        $this->assertSame('cancelled', $amendment->fresh()->status);
        $this->assertSame('5000.00', $booking->fresh()->price);

        $this->postWeb($user, $band, $booking, [
            'price'      => 5250,
            'signer_ids' => [$contact->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $booking->contractAmendments()->where('status', 'sent')->value('number'));
    }

    public function test_signed_amendment_cannot_be_cancelled(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $amendment->update(['status' => 'completed']);

        $this->actingAs($user)
            ->post(route('Cancel Contract Amendment', [
                'band' => $band, 'booking' => $booking, 'contractAmendment' => $amendment,
            ]))
            ->assertSessionHasErrors('Cannot cancel');
    }

    public function test_user_outside_the_band_cannot_amend(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->post(route('Store Contract Amendment', ['band' => $band, 'booking' => $booking]), [
                'price'      => 5500,
                'signer_ids' => [$contact->id],
            ])
            ->assertStatus(403);

        $this->assertSame(0, ContractAmendment::count());
    }

    public function test_mobile_store_list_and_view_url(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $token = $user->createToken('test-device')->plainTextToken;
        $base = "/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/amendments";

        $response = $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->postJson($base, [
                'price'      => 5500,
                'events'     => [['id' => $event->id, 'end_time' => '23:30']],
                'signer_ids' => [$contact->id],
            ]);

        $response->assertCreated()
            ->assertJsonPath('amendment.number', 1)
            ->assertJsonPath('amendment.status', 'sent')
            ->assertJsonPath('amendment.has_pdf', true)
            ->assertJsonCount(1, 'amendments');
        $this->assertContains('Price: $5,000.00 → $5,500.00', $response->json('amendment.summary'));

        $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->getJson($base)
            ->assertOk()
            ->assertJsonPath('amendments.0.title', 'Amendment No. 1');

        $id = $response->json('amendment.id');
        $url = $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->getJson("{$base}/{$id}/view-url")
            ->assertOk()
            ->json('url');

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_mobile_rejects_signer_from_another_booking(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $stranger = Contacts::factory()->create(['band_id' => $band->id]);
        $token = $user->createToken('test-device')->plainTextToken;

        $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->postJson("/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/amendments", [
                'price'      => 5500,
                'signer_ids' => [$stranger->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('signer_ids.0');
    }

    public function test_mobile_cancel_and_cross_booking_amendment_is_not_found(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $otherBooking = Bookings::factory()->create(['band_id' => $band->id]);
        $token = $user->createToken('test-device')->plainTextToken;

        $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->postJson("/api/mobile/bands/{$band->id}/bookings/{$otherBooking->id}/contract/amendments/{$amendment->id}/cancel")
            ->assertNotFound();

        $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->postJson("/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/amendments/{$amendment->id}/cancel")
            ->assertOk()
            ->assertJsonPath('amendments.0.status', 'cancelled');
    }

    public function test_contract_page_lists_amendments_and_event_times(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $this->sentAmendment($booking, $event);

        $this->actingAs($user)
            ->get(route('Booking Contract', ['band' => $band, 'booking' => $booking]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Bookings/Contract')
                ->where('amendments.0.title', 'Amendment No. 1')
                ->where('amendments.0.status', 'sent')
                ->where('amendments.0.summary.1', 'Price: $5,000.00 → $5,500.00')
                ->where('amendmentEvents.0.id', $event->id)
                ->where('amendmentEvents.0.end_time', '23:00'));
    }

    public function test_signing_a_note_only_amendment_still_signals_clients_to_refresh(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $amendment->update(['changeset' => ['price' => null, 'events' => []], 'note' => 'Extra terms.']);
        $this->fakeSignedPandaDoc();
        \Illuminate\Support\Facades\Event::fake([\App\Events\BandDataChanged::class]);

        app(ContractCompletionService::class)->markAmendmentCompleted($amendment->fresh());

        $this->assertSame('completed', $amendment->fresh()->status);
        \Illuminate\Support\Facades\Event::assertDispatched(
            \App\Events\BandDataChanged::class,
            fn ($e) => $e->model === 'bookings' && $e->id === $booking->id && $e->bandId === $band->id,
        );
    }

    private function memberWith(Bands $band, array $permissions): User
    {
        $member = User::factory()->create();
        $band->members()->create(['user_id' => $member->id]);
        setPermissionsTeamId($band->id);
        foreach ($permissions as $permission) {
            \Spatie\Permission\Models\Permission::findOrCreate($permission);
        }
        $member->givePermissionTo($permissions);
        setPermissionsTeamId(0);

        return $member;
    }

    public function test_read_only_member_can_view_but_not_send_or_cancel(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        Storage::disk('s3')->put($amendment->getFilePath(), '%PDF');
        $reader = $this->memberWith($band, ['read:bookings']);

        $this->actingAs($reader)
            ->post(route('Store Contract Amendment', ['band' => $band, 'booking' => $booking]), [
                'price' => 6000, 'signer_ids' => [$contact->id],
            ])->assertForbidden();

        $this->actingAs($reader)
            ->post(route('Cancel Contract Amendment', ['band' => $band, 'booking' => $booking, 'contractAmendment' => $amendment]))
            ->assertForbidden();
        $this->assertSame('sent', $amendment->fresh()->status);

        $this->actingAs($reader)
            ->get(route('View Contract Amendment', ['band' => $band, 'booking' => $booking, 'contractAmendment' => $amendment]))
            ->assertOk();
    }

    public function test_member_without_booking_access_cannot_view_the_pdf(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        Storage::disk('s3')->put($amendment->getFilePath(), '%PDF');
        $other = $this->memberWith($band, ['read:events']);

        $this->actingAs($other)
            ->get(route('View Contract Amendment', ['band' => $band, 'booking' => $booking, 'contractAmendment' => $amendment]))
            ->assertForbidden();
    }

    public function test_a_draft_still_being_prepared_cannot_be_cancelled_but_a_stale_one_can(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $amendment->update(['status' => 'draft', 'envelope_id' => null]);
        $service = app(\App\Services\SignedContractAmendmentService::class);

        try {
            $service->cancel($amendment->fresh());
            $this->fail('A fresh draft should not be cancellable.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('still being prepared', $e->getMessage());
        }
        $this->assertSame('draft', $amendment->fresh()->status);

        $this->travel(\App\Services\SignedContractAmendmentService::STALE_DRAFT_MINUTES + 1)->minutes();
        $service->cancel($amendment->fresh());
        $this->assertSame('cancelled', $amendment->fresh()->status);
    }

    public function test_send_that_fails_after_pandadoc_has_the_document_keeps_the_amendment(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) {
            $url = $request->url();
            if ($request->method() === 'POST' && str_ends_with($url, '/send')) {
                return Http::response(['detail' => 'timeout'], 504);
            }
            if ($request->method() === 'PATCH') {
                return Http::response(['detail' => 'nope'], 500);
            }
            if ($request->method() === 'POST') {
                return Http::response(['id' => 'kept-envelope'], 201);
            }

            return Http::response(['id' => 'kept-envelope', 'status' => 'document.draft'], 200);
        });

        $this->postWeb($user, $band, $booking, [
            'price' => 5500, 'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Amendment failed');

        $amendment = $booking->contractAmendments()->sole();
        $this->assertSame('sent', $amendment->status);
        $this->assertSame('kept-envelope', $amendment->envelope_id);
        Storage::disk('s3')->assertExists($amendment->getFilePath());
    }

    public function test_send_that_fails_after_pandadoc_has_the_document_is_cancelled_when_voided(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/send')) {
                return Http::response(['detail' => 'boom'], 500);
            }
            if ($request->method() === 'PATCH') {
                return Http::response([], 204);
            }

            return Http::response(['id' => 'void-envelope', 'status' => 'document.draft'], 201);
        });

        $this->postWeb($user, $band, $booking, [
            'price' => 5500, 'signer_ids' => [$contact->id],
        ])->assertSessionHasErrors('Amendment failed');

        $this->assertSame('cancelled', $booking->contractAmendments()->sole()->status);
    }

    public function test_completion_pins_the_deposit_promised_in_the_amendment(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        $changeset = $amendment->changeset;
        $changeset['deposit'] = '2500.00';
        $amendment->update(['changeset' => $changeset]);

        // The booking is edited while the amendment awaits signature.
        $booking->update(['price' => 6000]);
        $this->fakeSignedPandaDoc();

        app(ContractCompletionService::class)->markAmendmentCompleted($amendment->fresh());

        $booking->refresh();
        $this->assertSame('5500.00', $booking->price);
        $this->assertSame('2500.00', $booking->expected_deposit_amount);
    }

    public function test_sent_amendment_records_the_deposit_it_promises(): void
    {
        [$user, $band, $booking, $event, $contact] = $this->signedBooking();

        $this->postWeb($user, $band, $booking, [
            'price' => 5500, 'signer_ids' => [$contact->id],
        ])->assertSessionHasNoErrors();

        $this->assertSame('2500.00', $booking->contractAmendments()->sole()->changeset['deposit']);
    }

    public function test_completion_refreshes_the_payout_base(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $payout = \App\Models\Payout::create([
            'payable_type'    => Bookings::class,
            'payable_id'      => $booking->id,
            'band_id'         => $band->id,
            'base_amount'     => 5000,
            'adjusted_amount' => 5000,
        ]);
        $amendment = $this->sentAmendment($booking, $event);
        $this->fakeSignedPandaDoc();

        app(ContractCompletionService::class)->markAmendmentCompleted($amendment);

        $payout->refresh();
        $this->assertSame('5500.00', $payout->base_amount);
        $this->assertSame('5500.00', $payout->adjusted_amount);
    }

    public function test_a_reduction_the_changed_event_cannot_absorb_comes_off_the_others(): void
    {
        [$user, $band, $booking, $event] = $this->signedBooking();
        $event->update(['value' => 1000]);
        $other = Events::factory()->create([
            'eventable_type' => Bookings::class,
            'eventable_id'   => $booking->id,
            'start_time'     => '12:00',
            'end_time'       => '14:00',
            'value'          => 4000,
        ]);
        $amendment = $this->sentAmendment($booking, $event);
        $changeset = $amendment->changeset;
        $changeset['price'] = ['from' => '5000.00', 'to' => '3000.00'];
        $amendment->update(['changeset' => $changeset]);
        $this->fakeSignedPandaDoc();

        app(ContractCompletionService::class)->markAmendmentCompleted($amendment->fresh());

        $this->assertSame('0.00', $event->fresh()->value);
        $this->assertSame('3000.00', $other->fresh()->value);
        $this->assertSame('3000.00', $booking->fresh()->price);
    }

    public function test_portal_dashboard_shows_sent_and_signed_amendments_only(): void
    {
        [, , $booking, $event, $contact] = $this->signedBooking();
        $signed = $this->sentAmendment($booking, $event, 'signed-envelope');
        $signed->update(['status' => ContractAmendment::STATUS_COMPLETED, 'note' => 'Extra 30 minutes.']);
        $this->sentAmendment($booking, $event, 'sent-envelope', 2);
        foreach ([ContractAmendment::STATUS_DRAFT, ContractAmendment::STATUS_CANCELLED] as $i => $status) {
            $this->sentAmendment($booking, $event, "hidden-{$i}", 3 + $i)->update(['status' => $status]);
        }

        $this->actingAs($contact, 'contact')
            ->get(route('portal.dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Contact/Dashboard')
                ->has('bookings.0.amendments', 2)
                ->where('bookings.0.amendments.0.title', 'Amendment No. 1')
                ->where('bookings.0.amendments.0.is_signed', true)
                ->where('bookings.0.amendments.0.note', 'Extra 30 minutes.')
                ->where('bookings.0.amendments.0.summary', [
                    'Sat 6/12/2027 – Reception: end 11:00 PM → 11:30 PM',
                    'Price: $5,000.00 → $5,500.00',
                ])
                ->where('bookings.0.amendments.0.download_url', route('portal.booking.contract.amendment', [
                    'booking' => $booking->id, 'contractAmendment' => $signed->id,
                ]))
                ->where('bookings.0.amendments.1.title', 'Amendment No. 2')
                ->where('bookings.0.amendments.1.is_signed', false)
            );
    }

    public function test_portal_contact_can_download_only_their_visible_amendments(): void
    {
        [, $band, $booking, $event, $contact] = $this->signedBooking();
        $amendment = $this->sentAmendment($booking, $event);
        Storage::disk('s3')->put($amendment->getFilePath(), '%PDF-amendment');
        $download = fn ($who, $amendmentId, $bookingId = null) => $this->actingAs($who, 'contact')
            ->get(route('portal.booking.contract.amendment', [
                'booking' => $bookingId ?? $booking->id, 'contractAmendment' => $amendmentId,
            ]));

        $response = $download($contact, $amendment->id)->assertOk();
        $this->assertSame('%PDF-amendment', $response->streamedContent());
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));

        $stranger = Contacts::factory()->create(['band_id' => $band->id]);
        $download($stranger, $amendment->id)->assertForbidden();

        $otherBooking = Bookings::factory()->create(['band_id' => $band->id]);
        $otherBooking->contacts()->attach($contact->id, ['role' => 'Client', 'is_primary' => false]);
        $download($contact, $amendment->id, $otherBooking->id)->assertNotFound();

        $amendment->update(['status' => ContractAmendment::STATUS_CANCELLED]);
        $download($contact, $amendment->id)->assertNotFound();
    }
}
