<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Events;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Timeline items carry an optional `end` set in the app's timeline editor.
 * Regression coverage for the backend dropping it on save and on read, which
 * made every item run until the next one started, so an end that left a gap
 * before the next item was lost.
 */
class EventTimelineEndTest extends TestCase
{
    use RefreshDatabase;

    private Bands $band;
    private Events $event;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->band = Bands::factory()->create();
        $this->band->owners()->create(['user_id' => $user->id]);
        $booking = Bookings::factory()->create(['band_id' => $this->band->id]);

        $this->event = Events::factory()->create([
            'eventable_id'    => $booking->id,
            'eventable_type'  => Bookings::class,
            'date'            => '2026-12-20',
            'additional_data' => (object) [
                'times' => [
                    ['title' => 'Load In', 'time' => '2026-12-20 15:00', 'end' => '2026-12-20 15:30'],
                    ['title' => 'Dinner', 'time' => '2026-12-20 18:00'],
                ],
            ],
        ]);

        $this->token = $user->createToken('test-device')->plainTextToken;
    }

    private function api()
    {
        return $this->withToken($this->token)->withHeaders(['X-Band-ID' => $this->band->id]);
    }

    private function storedTimes(): array
    {
        return array_map(fn ($t) => (array) $t, $this->event->fresh()->additional_data->times);
    }

    public function test_show_returns_each_items_end(): void
    {
        $this->api()->getJson("/api/mobile/events/{$this->event->key}")
            ->assertOk()
            ->assertJsonPath('event.timeline.0.end', '2026-12-20 15:30')
            ->assertJsonStructure(['event' => ['timeline' => [['title', 'time', 'end']]]])
            ->assertJsonPath('event.timeline.1.end', null);
    }

    public function test_update_stores_ends_that_leave_a_gap_and_clears_null_ones(): void
    {
        $this->api()->patchJson("/api/mobile/events/{$this->event->key}", [
            'timeline' => [
                ['title' => 'Load In', 'time' => '2026-12-20 15:00', 'end' => null],
                ['title' => 'Soundcheck', 'time' => '2026-12-20 16:00', 'end' => '2026-12-20 16:30'],
                ['title' => 'Dinner', 'time' => '2026-12-20 18:00', 'end' => '2026-12-20 18:45'],
            ],
        ])->assertOk();

        // assertEquals: the JSON column doesn't keep key order.
        $this->assertEquals([
            ['title' => 'Load In', 'time' => '2026-12-20 15:00'],
            ['title' => 'Soundcheck', 'time' => '2026-12-20 16:00', 'end' => '2026-12-20 16:30'],
            ['title' => 'Dinner', 'time' => '2026-12-20 18:00', 'end' => '2026-12-20 18:45'],
        ], $this->storedTimes());

        $this->api()->getJson("/api/mobile/events/{$this->event->key}")
            ->assertJsonPath('event.timeline.1.end', '2026-12-20 16:30');
    }

    public function test_update_from_an_app_without_ends_keeps_the_stored_ones(): void
    {
        // Older app versions send entries with no `end` key at all.
        $this->api()->patchJson("/api/mobile/events/{$this->event->key}", [
            'timeline' => [
                ['title' => 'Load In', 'time' => '2026-12-20 15:00'],
                ['title' => 'Dinner', 'time' => '2026-12-20 19:00'],
            ],
        ])->assertOk();

        // assertEquals: the JSON column doesn't keep key order.
        $this->assertEquals([
            ['title' => 'Load In', 'time' => '2026-12-20 15:00', 'end' => '2026-12-20 15:30'],
            ['title' => 'Dinner', 'time' => '2026-12-20 19:00'],
        ], $this->storedTimes());
    }

    public function test_update_from_an_app_without_ends_matches_times_written_with_a_t(): void
    {
        $this->event->update(['additional_data' => (object) ['times' => [
            ['title' => 'Load In', 'time' => '2026-12-20T15:00', 'end' => '2026-12-20 15:30'],
        ]]]);

        // The app sends the same time back as "2026-12-20 15:00".
        $this->api()->patchJson("/api/mobile/events/{$this->event->key}", [
            'timeline' => [['title' => 'Load In', 'time' => '2026-12-20 15:00']],
        ])->assertOk();

        $this->assertEquals(
            [['title' => 'Load In', 'time' => '2026-12-20 15:00', 'end' => '2026-12-20 15:30']],
            $this->storedTimes(),
        );
    }

    public function test_update_rejects_an_overlong_end(): void
    {
        $this->api()->patchJson("/api/mobile/events/{$this->event->key}", [
            'timeline' => [['title' => 'Load In', 'time' => '15:00', 'end' => str_repeat('1', 21)]],
        ])->assertUnprocessable()->assertJsonValidationErrors('timeline.0.end');
    }
}
