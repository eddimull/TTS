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

    private function sentAmendment(Bookings $booking, Events $event, string $envelope = 'amend-envelope'): ContractAmendment
    {
        return ContractAmendment::create([
            'booking_id'  => $booking->id,
            'contract_id' => $booking->contract->id,
            'number'      => 1,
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
}
