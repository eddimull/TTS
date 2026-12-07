<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\Events;
use App\Models\User;
use App\Services\PdfGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BookingContractDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_owner_can_download_contract_pdf(): void
    {
        Storage::fake('s3');

        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $booking = Bookings::factory()->create([
            'band_id' => $band->id,
            'status'  => 'draft',
        ]);

        $filePath = "contracts/bookings/{$booking->id}/contract.pdf";
        Storage::disk('s3')->put($filePath, '%PDF-1.4 fake pdf bytes');

        $booking->contract()->create([
            'author_id' => $user->id,
            'status'    => 'completed',
            'asset_url' => $filePath,
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->get("/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/download");

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $band = Bands::factory()->create();
        $booking = Bookings::factory()->create([
            'band_id' => $band->id,
            'status'  => 'draft',
        ]);

        $this->getJson("/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/download")
            ->assertUnauthorized();
    }

    public function test_external_contract_without_asset_returns_404(): void
    {
        Storage::fake('s3');

        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $booking = Bookings::factory()->create([
            'band_id'         => $band->id,
            'status'          => 'draft',
            'contract_option' => 'external',
        ]);

        $booking->contract()->create([
            'author_id' => $user->id,
            'status'    => 'pending',
            'asset_url' => null,
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->get("/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/download")
            ->assertNotFound();
    }

    /**
     * A band whose address and logo let it render a contract.
     *
     * @return array{0: User, 1: Bands}
     */
    private function contractReadyBand(): array
    {
        $this->withoutVite();

        $user = User::factory()->create();
        $band = Bands::factory()->create([
            'address' => '123 Test St',
            'city'    => 'Lafayette',
            'state'   => 'LA',
            'zip'     => '70506',
        ]);
        $band->owners()->create(['user_id' => $user->id]);

        return [$user, $band];
    }

    /**
     * Swap in a PDF generator that keeps the rendered HTML, so tests can see
     * whose signature blocks it carries. Bind it after the fixtures exist:
     * model observers resolve the generator too.
     */
    private function capturePdfHtml(): \ArrayObject
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('logo.png', 'fake image content');

        $rendered = new \ArrayObject();
        $mock = \Mockery::mock(PdfGeneratorService::class);
        $mock->shouldReceive('generateFromHtml')
            ->andReturnUsing(function (string $html) use ($rendered) {
                $rendered[] = $html;

                return '%PDF-1.4 generated';
            });
        $this->app->instance(PdfGeneratorService::class, $mock);

        return $rendered;
    }

    private function download(User $user, Bands $band, Bookings $booking, array $query = [])
    {
        $url = "/api/mobile/bands/{$band->id}/bookings/{$booking->id}/contract/download";
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        return $this->withToken($user->createToken('test-device')->plainTextToken)
            ->withHeaders(['X-Band-ID' => $band->id, 'Accept' => 'application/json'])
            ->get($url);
    }

    private function draftBooking(Bands $band, User $user, array $contract = []): Bookings
    {
        $booking = Bookings::factory()->create([
            'band_id'         => $band->id,
            'status'          => 'draft',
            'contract_option' => 'default',
        ]);
        $booking->contract()->create(array_merge([
            'author_id' => $user->id,
            'status'    => 'pending',
        ], $contract));
        Events::factory()->create([
            'eventable_type' => Bookings::class,
            'eventable_id'   => $booking->id,
            'date'           => now()->addDays(30)->format('Y-m-d'),
        ]);

        return $booking;
    }

    public function test_draft_contract_download_uses_the_chosen_signers(): void
    {
        [$user, $band] = $this->contractReadyBand();

        $booking = $this->draftBooking($band, $user);
        $first  = Contacts::factory()->create(['band_id' => $band->id, 'name' => 'First Contact']);
        $second = Contacts::factory()->create(['band_id' => $band->id, 'name' => 'Second Contact']);
        $third  = Contacts::factory()->create(['band_id' => $band->id, 'name' => 'Third Contact']);
        $booking->contacts()->attach([$first->id, $second->id, $third->id], ['role' => 'Client']);

        $rendered = $this->capturePdfHtml();
        $response = $this->download($user, $band, $booking, ['signer_ids' => [$third->id, $second->id]]);

        $response->assertOk();
        $this->assertSame('%PDF-1.4 generated', $response->streamedContent());
        $this->assertCount(1, $rendered);
        $html = $rendered[0];
        // The Buyer is the chosen signers, in the order they were picked.
        $this->assertStringContainsString('<strong>Third Contact and Second Contact</strong>', $html);
        $this->assertStringContainsString('signature:signer1', $html);
        $this->assertStringContainsString('signature:signer2', $html);
        $this->assertStringNotContainsString('signature:signer3', $html);
    }

    public function test_draft_contract_download_without_signers_defaults_to_first_contact(): void
    {
        [$user, $band] = $this->contractReadyBand();

        $booking = $this->draftBooking($band, $user);
        $first  = Contacts::factory()->create(['band_id' => $band->id, 'name' => 'First Contact']);
        $second = Contacts::factory()->create(['band_id' => $band->id, 'name' => 'Second Contact']);
        $booking->contacts()->attach([$first->id, $second->id], ['role' => 'Client']);

        $rendered = $this->capturePdfHtml();
        $this->download($user, $band, $booking)->assertOk();

        $this->assertCount(1, $rendered);
        $this->assertStringContainsString('<strong>First Contact</strong>', $rendered[0]);
        $this->assertStringNotContainsString('signature:signer2', $rendered[0]);
    }

    public function test_signer_not_on_the_booking_is_rejected(): void
    {
        [$user, $band] = $this->contractReadyBand();

        $booking = $this->draftBooking($band, $user);
        $outsider = Contacts::factory()->create(['band_id' => $band->id]);

        $rendered = $this->capturePdfHtml();
        $this->download($user, $band, $booking, ['signer_ids' => [$outsider->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('signer_ids.0');

        $this->assertCount(0, $rendered);
    }

    public function test_amended_draft_regenerates_instead_of_serving_the_stale_sent_pdf(): void
    {
        [$user, $band] = $this->contractReadyBand();

        // What ContractAmendmentService leaves behind: the old sent PDF.
        Storage::disk('s3')->put('old/sent.pdf', '%PDF-1.4 stale');
        $booking = $this->draftBooking($band, $user, ['asset_url' => '/old/sent.pdf']);
        $contact = Contacts::factory()->create(['band_id' => $band->id]);
        $booking->contacts()->attach($contact->id, ['role' => 'Client']);

        $rendered = $this->capturePdfHtml();
        $response = $this->download($user, $band, $booking);

        $response->assertOk();
        $this->assertSame('%PDF-1.4 generated', $response->streamedContent());
        $this->assertCount(1, $rendered);
    }

    public function test_sent_contract_serves_the_stored_pdf_even_when_signers_are_given(): void
    {
        [$user, $band] = $this->contractReadyBand();

        $booking = $this->draftBooking($band, $user, ['asset_url' => '/sent/contract.pdf']);
        $booking->update(['status' => 'pending']);
        $contact = Contacts::factory()->create(['band_id' => $band->id]);
        $booking->contacts()->attach($contact->id, ['role' => 'Client']);

        $rendered = $this->capturePdfHtml();
        Storage::disk('s3')->put('sent/contract.pdf', '%PDF-1.4 as sent');

        $response = $this->download($user, $band, $booking, ['signer_ids' => [$contact->id]]);

        $response->assertOk();
        $this->assertSame('%PDF-1.4 as sent', $response->streamedContent());
        $this->assertCount(0, $rendered);
    }
}
