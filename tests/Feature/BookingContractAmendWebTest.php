<?php

namespace Tests\Feature;

use App\Exceptions\PandaDocVoidException;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BookingContractAmendWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_amend_resets_booking_and_redirects_back(): void
    {
        Config::set('services.pandadoc.api_key', 'fake-api-key');
        Http::fake(['api.pandadoc.com/*' => Http::response([], 200)]);

        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $booking = Bookings::factory()->create([
            'band_id'         => $band->id,
            'status'          => 'pending',
            'contract_option' => 'default',
        ]);
        $booking->contract()->create([
            'author_id'   => $user->id,
            'status'      => 'sent',
            'envelope_id' => 'pd-doc-789',
        ]);

        $response = $this->actingAs($user)->post(
            route('Amend Booking Contract', ['band' => $band, 'booking' => $booking])
        );

        $response->assertRedirect();
        $this->assertSame('draft', $booking->fresh()->status);
        $this->assertSame('pending', $booking->fresh()->contract->status);
    }

    public function test_void_failure_shows_friendly_error_without_upstream_body(): void
    {
        Config::set('services.pandadoc.api_key', 'fake-api-key');
        Http::fake(function ($request) {
            if ($request->method() === 'PATCH') {
                return Http::response(['detail' => 'upstream-secret-detail'], 400);
            }

            return Http::response(['id' => 'pd-doc-789', 'status' => 'document.sent'], 200);
        });
        Exceptions::fake();

        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);
        $booking = Bookings::factory()->create([
            'band_id'         => $band->id,
            'status'          => 'pending',
            'contract_option' => 'default',
        ]);
        $booking->contract()->create([
            'author_id'   => $user->id,
            'status'      => 'sent',
            'envelope_id' => 'pd-doc-789',
        ]);

        $response = $this->actingAs($user)
            ->post(route('Amend Booking Contract', ['band' => $band, 'booking' => $booking]));

        $response->assertRedirect()->assertSessionHasErrors('Amend failed');
        $this->assertStringNotContainsString(
            'upstream-secret-detail',
            session('errors')->first('Amend failed')
        );
        Exceptions::assertReported(PandaDocVoidException::class);
        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_member_without_booking_write_access_cannot_void_the_contract(): void
    {
        Config::set('services.pandadoc.api_key', 'fake-api-key');
        Http::fake(['api.pandadoc.com/*' => Http::response([], 200)]);

        $owner = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $owner->id]);
        $booking = Bookings::factory()->create([
            'band_id'         => $band->id,
            'status'          => 'pending',
            'contract_option' => 'default',
        ]);
        $booking->contract()->create([
            'author_id'   => $owner->id,
            'status'      => 'sent',
            'envelope_id' => 'pd-doc-789',
        ]);
        $reader = $this->memberWith($band, ['read:bookings']);

        $this->actingAs($reader)
            ->post(route('Amend Booking Contract', ['band' => $band, 'booking' => $booking]))
            ->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertSame('sent', $booking->fresh()->contract->status);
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
}
