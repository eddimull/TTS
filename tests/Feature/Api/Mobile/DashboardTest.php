<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\BandOwners;
use App\Models\Bands;
use App\Models\BandSubs;
use App\Models\Bookings;
use App\Models\EventMember;
use App\Models\Events;
use App\Models\EventTypes;
use App\Models\RehearsalSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_requires_authentication(): void
    {
        $this->getJson('/api/mobile/dashboard')->assertUnauthorized();
    }

    public function test_dashboard_returns_events_for_authenticated_user(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(7)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/mobile/dashboard');

        $response->assertOk()
            ->assertJsonStructure([
                'events',
                'upcoming_charts',
            ]);

        $this->assertIsArray($response->json('events'));
        $this->assertIsArray($response->json('upcoming_charts'));
    }

    public function test_dashboard_returns_empty_arrays_for_user_with_no_bands(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/mobile/dashboard');

        $response->assertOk();
        $this->assertEmpty($response->json('events'));
        $this->assertEmpty($response->json('upcoming_charts'));
    }

    public function test_dashboard_events_are_sorted_by_date_ascending(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);
        $eventType = EventTypes::factory()->create();

        $later = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $later->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(14)->format('Y-m-d'),
        ]);

        $sooner = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $sooner->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(3)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/mobile/dashboard');

        $response->assertOk();
        $dates = collect($response->json('events'))->pluck('date')->toArray();
        $sorted = $dates;
        sort($sorted);
        $this->assertEquals($sorted, $dates, 'events should be sorted by date ascending');
    }

    /**
     * Regression for production user 40 (Wesley): a sub-only user saw their
     * events on web but got an EMPTY dashboard on mobile.
     *
     * Cause: UserEventsService::getEvents() branches on $user->hasRole('sub'),
     * which Spatie evaluates against the CURRENT permissions team. The mobile
     * DashboardController only calls Auth::setUser() and never sets the team,
     * so hasRole('sub') returned false, the sub branch was skipped, and the
     * user (with no band ownership/membership) fell through to zero events.
     */
    public function test_dashboard_returns_assigned_events_for_sub_only_user(): void
    {
        // `sub` role is global; assignments live at team 0.
        setPermissionsTeamId(0);
        Role::firstOrCreate(['name' => 'sub', 'guard_name' => 'web']);

        $band = Bands::factory()->create();

        $sub = User::factory()->create();
        $sub->assignRole('sub');
        BandSubs::firstOrCreate(['user_id' => $sub->id, 'band_id' => $band->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        $assigned = Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(7)->format('Y-m-d'),
        ]);

        // Assign the sub to the event (roster_member_id NULL == sub, like prod).
        EventMember::create([
            'event_id'         => $assigned->id,
            'band_id'          => $band->id,
            'user_id'          => $sub->id,
            'roster_member_id' => null,
            'name'             => $sub->name,
        ]);

        $token = $sub->createToken('test-device')->plainTextToken;

        // Simulate a fresh request: no permissions team is set, exactly as the
        // mobile DashboardController leaves it. Without the fix this yields 0
        // events because hasRole('sub') resolves false here.
        setPermissionsTeamId(0);
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId(null);

        $response = $this->withToken($token)->getJson('/api/mobile/dashboard');

        $response->assertOk();

        $ids = collect($response->json('events'))->pluck('id');
        $this->assertTrue(
            $ids->contains($assigned->id),
            'sub-only user must see their assigned event on the mobile dashboard',
        );
    }

    public function test_dashboard_includes_events_from_the_past_30_days(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->subDays(10)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/mobile/dashboard');

        $response->assertOk();
        $this->assertCount(1, $response->json('events'), 'expected the 10-day-old event in the past-30d window');
    }

    public function test_load_older_returns_events_in_the_requested_past_window(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        // 45 days ago: outside the initial 30d window, inside the load-older window.
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->subDays(45)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        // Initial dashboard (30d window) must NOT include the 45-day-old event.
        $initial = $this->withToken($token)->getJson('/api/mobile/dashboard');
        $initial->assertOk();
        $this->assertCount(0, $initial->json('events'));

        // load-older with before_date = now-30d should reach back to now-60d and find it.
        $before = now()->subDays(30)->toDateString();
        $older = $this->withToken($token)->getJson("/api/mobile/dashboard/load-older?before_date={$before}");

        $older->assertOk()->assertJsonStructure(['events']);
        $this->assertCount(1, $older->json('events'), 'expected the 45-day-old event in the load-older window');
    }

    public function test_load_older_accepts_the_iso_datetime_the_app_sends(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->subDays(45)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        // Dart's DateTime.toIso8601String() for a local midnight.
        $before = now()->subDays(30)->toDateString() . 'T00:00:00.000';
        $older = $this->withToken($token)->getJson("/api/mobile/dashboard/load-older?before_date={$before}");

        $older->assertOk();
        $this->assertCount(1, $older->json('events'), 'a datetime before_date must page back like a plain date');
    }

    public function test_load_older_returns_empty_when_before_date_missing(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/mobile/dashboard/load-older');

        $response->assertOk();
        $this->assertSame([], $response->json('events'));
    }

    public function test_load_older_requires_authentication(): void
    {
        $this->getJson('/api/mobile/dashboard/load-older?before_date=2026-01-01')
            ->assertUnauthorized();
    }

    /**
     * Regression: a real rehearsal on the dashboard must carry an `id` that
     * resolves at /api/mobile/rehearsals/{id}. The bug emitted events.id, which
     * 404'd as "No query results for model [App\Models\Rehearsal]".
     */
    public function test_dashboard_rehearsal_id_resolves_against_the_detail_route(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();

        // Create a decoy event first so the rehearsal's event row gets a HIGHER
        // events.id than the rehearsals.id — otherwise both would be 1 and the
        // test couldn't tell which key the payload echoed (the original bug
        // emitted events.id).
        $decoyBooking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $decoyBooking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(3)->format('Y-m-d'),
        ]);

        $schedule = \App\Models\RehearsalSchedule::factory()->weekly()->create(['band_id' => $band->id]);
        $rehearsal = \App\Models\Rehearsal::factory()->create([
            'rehearsal_schedule_id' => $schedule->id,
            'band_id'               => $band->id,
        ]);

        $event = Events::factory()->create([
            'eventable_id'   => $rehearsal->id,
            'eventable_type' => 'App\\Models\\Rehearsal',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(7)->format('Y-m-d'),
            'start_time'     => '19:00:00',
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $dashboard = $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->getJson('/api/mobile/dashboard');
        $dashboard->assertOk();

        $rehearsalItem = collect($dashboard->json('events'))
            ->firstWhere('event_source', 'rehearsal');

        $this->assertNotNull($rehearsalItem, 'expected the rehearsal in the dashboard payload');
        $this->assertSame($rehearsal->id, $rehearsalItem['id'], 'dashboard must emit the rehearsals.id, not events.id');
        $this->assertNotSame($event->id, $rehearsalItem['id'], 'dashboard must not emit events.id as the rehearsal id');

        // The id the dashboard handed back must resolve at the detail route.
        $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->getJson("/api/mobile/rehearsals/{$rehearsalItem['id']}")
            ->assertOk();
    }

    /**
     * Regression: a materialized scheduled (cancelled) rehearsal must carry
     * `is_cancelled === true` on the dashboard so the Flutter app renders the
     * cancelled styling instead of a normal blue marker/card. The dashboard
     * formatter previously dropped the flag entirely (PR #529 fixed the events
     * index but missed the dashboard). A booking row in the same payload must
     * carry `is_cancelled === false` (never null).
     */
    public function test_dashboard_marks_cancelled_rehearsal_and_leaves_booking_uncancelled(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();

        // A normal booking event — must report is_cancelled === false (not null).
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(3)->format('Y-m-d'),
        ]);

        // A materialized, cancelled rehearsal — must report is_cancelled === true.
        $schedule = \App\Models\RehearsalSchedule::factory()->weekly()->create(['band_id' => $band->id]);
        $rehearsal = \App\Models\Rehearsal::factory()->cancelled()->create([
            'rehearsal_schedule_id' => $schedule->id,
            'band_id'               => $band->id,
        ]);
        Events::factory()->create([
            'eventable_id'   => $rehearsal->id,
            'eventable_type' => 'App\\Models\\Rehearsal',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(7)->format('Y-m-d'),
            'start_time'     => '19:00:00',
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $dashboard = $this->withToken($token)
            ->withHeaders(['X-Band-ID' => $band->id])
            ->getJson('/api/mobile/dashboard');
        $dashboard->assertOk();

        $rehearsalItem = collect($dashboard->json('events'))
            ->firstWhere('event_source', 'rehearsal');
        $bookingItem = collect($dashboard->json('events'))
            ->firstWhere('event_source', 'booking');

        $this->assertNotNull($rehearsalItem, 'expected the rehearsal in the dashboard payload');
        $this->assertNotNull($bookingItem, 'expected the booking in the dashboard payload');

        $this->assertArrayHasKey('is_cancelled', $rehearsalItem);
        $this->assertSame(true, $rehearsalItem['is_cancelled'], 'cancelled rehearsal must report is_cancelled === true');
        $this->assertSame(false, $bookingItem['is_cancelled'], 'booking must report is_cancelled === false, not null');
    }

    public function test_load_newer_returns_virtual_rehearsals_inside_the_window(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        // Weekly schedule (factory pins day_of_week = wednesday, active = true).
        RehearsalSchedule::factory()->weekly()->create(['band_id' => $band->id]);

        $token = $user->createToken('test-device')->plainTextToken;

        $after  = now()->addDays(120)->toDateString();
        $before = now()->addDays(150)->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$after}&before_date={$before}");

        $response->assertOk()->assertJsonStructure(['events']);

        $events = collect($response->json('events'));
        $this->assertGreaterThanOrEqual(4, $events->count(),
            'a weekly schedule must produce ~4 virtual rehearsals in a 30-day window');
        $events->each(function ($e) use ($after, $before) {
            $this->assertGreaterThanOrEqual($after, $e['date']);
            $this->assertLessThan($before, $e['date']);
        });
    }

    public function test_load_newer_excludes_events_outside_the_window(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        // 3 years out — far beyond the requested window.
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addYears(3)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $after  = now()->addDays(90)->toDateString();
        $before = now()->addDays(120)->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$after}&before_date={$before}");

        $response->assertOk();
        $this->assertCount(0, $response->json('events'));

        // The same booking IS returned when the window reaches it.
        $after2  = now()->addYears(3)->subDays(15)->toDateString();
        $before2 = now()->addYears(3)->addDays(15)->toDateString();
        $reach = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$after2}&before_date={$before2}");
        $this->assertCount(1, $reach->json('events'));
    }

    public function test_load_newer_returns_empty_when_params_missing(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/mobile/dashboard/load-newer');

        $response->assertOk();
        $this->assertSame([], $response->json('events'));
    }

    public function test_load_newer_requires_authentication(): void
    {
        $this->getJson('/api/mobile/dashboard/load-newer?after_date=2026-01-01&before_date=2026-02-01')
            ->assertUnauthorized();
    }

    public function test_dashboard_without_to_still_returns_far_future_events(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addYears(3)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        // Old-client behavior preserved: no `to` → far-future booking included.
        $response = $this->withToken($token)->getJson('/api/mobile/dashboard');
        $response->assertOk();
        $this->assertCount(1, $response->json('events'));
    }

    public function test_dashboard_with_to_bounds_the_payload(): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addYears(3)->format('Y-m-d'),
        ]);
        // And one inside the bound.
        $near = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $near->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => now()->addDays(10)->format('Y-m-d'),
        ]);

        $token = $user->createToken('test-device')->plainTextToken;
        $to = now()->addDays(90)->toDateString();

        $response = $this->withToken($token)->getJson("/api/mobile/dashboard?to={$to}");
        $response->assertOk();
        $this->assertCount(1, $response->json('events'),
            'only the near booking should survive the to= bound');
    }

    // -------------------------------------------------------------------------
    // Date-param hardening
    // -------------------------------------------------------------------------

    /**
     * Create a band owned by a fresh user plus a booking event on $date.
     *
     * @return array{band: Bands, token: string}
     */
    private function bandWithBookingOn(string $date): array
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => $date,
        ]);

        return [
            'band'  => $band,
            'token' => $user->createToken('test-device')->plainTextToken,
        ];
    }

    public static function garbageDateProvider(): array
    {
        return [
            'not a date'      => ['not-a-date'],
            'empty-ish'       => ['%20'],
            'partial'         => ['2026-13'],
            'wrong format'    => ['07/25/2026'],
            'impossible date' => ['2026-02-31'],
            'injection-ish'   => ['0000-00-00'],
        ];
    }

    /**
     * @dataProvider garbageDateProvider
     */
    public function test_dashboard_garbage_to_behaves_as_absent(string $garbage): void
    {
        // Booking 3 years out: returned under old-client (no `to`) behavior.
        ['token' => $token] = $this->bandWithBookingOn(now()->addYears(3)->format('Y-m-d'));

        $response = $this->withToken($token)->getJson("/api/mobile/dashboard?to={$garbage}");

        $response->assertOk();
        $this->assertCount(1, $response->json('events'),
            "garbage to={$garbage} must be ignored, falling back to unbounded default");
    }

    public function test_dashboard_to_is_clamped_to_the_forward_horizon(): void
    {
        // 7 years out: inside a naive 20-year horizon, beyond the 6-year clamp.
        ['token' => $token] = $this->bandWithBookingOn(now()->addYears(7)->format('Y-m-d'));

        $to = now()->addYears(20)->toDateString();
        $response = $this->withToken($token)->getJson("/api/mobile/dashboard?to={$to}");

        $response->assertOk();
        $this->assertCount(0, $response->json('events'),
            'a 20-year `to` must clamp to +6 years, excluding the 7-year-out booking');
    }

    /**
     * @dataProvider garbageDateProvider
     */
    public function test_load_older_returns_empty_for_garbage_before_date(string $garbage): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-older?before_date={$garbage}");

        $response->assertOk();
        $this->assertSame([], $response->json('events'));
    }

    public static function garbageDatetimeProvider(): array
    {
        return [
            'bare T'           => ['2026-11-06T'],
            'dot only'         => ['2026-11-06T.'],
            'impossible time'  => ['2026-11-06T99:99:99'],
            'no seconds'       => ['2026-11-06T00:00'],
            'impossible date'  => ['2026-02-31T00:00:00.000'],
        ];
    }

    /**
     * @dataProvider garbageDatetimeProvider
     */
    public function test_load_older_returns_empty_for_malformed_datetime_before_date(string $garbage): void
    {
        $user = User::factory()->create();
        $band = Bands::factory()->create();
        $band->owners()->create(['user_id' => $user->id]);

        $eventType = EventTypes::factory()->create();
        $booking = Bookings::factory()->create(['band_id' => $band->id]);
        // Inside the window a valid 2026-11-06 bound would cover.
        Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'event_type_id'  => $eventType->id,
            'date'           => '2026-10-20',
        ]);

        $token = $user->createToken('test-device')->plainTextToken;

        $response = $this->withToken($token)
            ->getJson('/api/mobile/dashboard/load-older?before_date=' . urlencode($garbage));

        $response->assertOk();
        $this->assertSame([], $response->json('events'));
    }

    /**
     * @dataProvider garbageDateProvider
     */
    public function test_load_newer_returns_empty_for_garbage_after_date(string $garbage): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;
        $before = now()->addDays(30)->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$garbage}&before_date={$before}");

        $response->assertOk();
        $this->assertSame([], $response->json('events'));
    }

    /**
     * @dataProvider garbageDateProvider
     */
    public function test_load_newer_returns_empty_for_garbage_before_date(string $garbage): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-device')->plainTextToken;
        $after = now()->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$after}&before_date={$garbage}");

        $response->assertOk();
        $this->assertSame([], $response->json('events'));
    }

    public function test_load_newer_returns_empty_for_inverted_window(): void
    {
        // A real event sits inside the (reversed) span, so a non-empty result
        // would mean the inversion check is missing rather than the data.
        ['token' => $token] = $this->bandWithBookingOn(now()->addDays(15)->format('Y-m-d'));

        $after  = now()->addDays(30)->toDateString();
        $before = now()->addDays(10)->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$after}&before_date={$before}");

        $response->assertOk();
        $this->assertSame([], $response->json('events'), 'before_date < after_date must yield no events');
    }

    public function test_load_newer_returns_empty_for_equal_bounds(): void
    {
        ['token' => $token] = $this->bandWithBookingOn(now()->addDays(20)->format('Y-m-d'));

        $same = now()->addDays(20)->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$same}&before_date={$same}");

        $response->assertOk();
        $this->assertSame([], $response->json('events'), 'before_date == after_date is an empty window');
    }

    public function test_load_newer_before_date_is_clamped_to_the_forward_horizon(): void
    {
        // 7 years out: beyond the 6-year clamp, inside a naive 20-year window.
        ['token' => $token] = $this->bandWithBookingOn(now()->addYears(7)->format('Y-m-d'));

        $after  = now()->addYears(6)->subDays(30)->toDateString();
        $before = now()->addYears(20)->toDateString();

        $response = $this->withToken($token)
            ->getJson("/api/mobile/dashboard/load-newer?after_date={$after}&before_date={$before}");

        $response->assertOk();
        $this->assertCount(0, $response->json('events'),
            'a 20-year before_date must clamp to +6 years, excluding the 7-year-out booking');
    }
}
