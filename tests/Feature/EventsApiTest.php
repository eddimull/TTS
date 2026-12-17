<?php

namespace Tests\Feature;

use App\Models\BandApiToken;
use App\Models\BandEvents;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Events;
use App\Models\EventTypes;
use App\Services\BandApi\BandEventsQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET and PATCH /api/events/{id} on the band developer API.
 */
class EventsApiTest extends TestCase
{
    use RefreshDatabase;

    private Bands $band;
    private Events $event;
    private string $writeToken;
    private string $readToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('db:seed', ['--class' => 'ApiPermissionsSeeder']);

        $this->band = Bands::factory()->create();
        $type = EventTypes::factory()->create(['name' => 'Wedding']);
        $booking = Bookings::factory()->create(['band_id' => $this->band->id, 'event_type_id' => $type->id, 'name' => 'Smith Wedding']);
        $this->event = Events::factory()->create([
            'eventable_type' => Bookings::class,
            'eventable_id' => $booking->id,
            'event_type_id' => $type->id,
            'title' => 'Smith Wedding',
            'date' => '2026-11-14',
            'start_time' => '18:00',
            'end_time' => '22:00',
            'venue_address' => '1 Old St',
            'additional_data' => [
                'times' => [['title' => 'Load In', 'time' => '2026-11-14 14:00']],
                'attire' => 'Suits',
                'backline_provided' => true,
                'wedding' => ['onsite' => true, 'colors' => 'Sage', 'dances' => [['title' => 'First Dance', 'data' => 'At Last']]],
            ],
        ]);

        $this->writeToken = $this->token(['api:read-events', 'api:write-events']);
        $this->readToken = $this->token(['api:read-events', 'api:write-bookings']);
    }

    private function token(array $permissions, ?Bands $band = null): string
    {
        $plain = Str::random(60);
        BandApiToken::create([
            'band_id' => ($band ?? $this->band)->id,
            'token' => hash('sha256', $plain),
            'name' => 'Test',
            'is_active' => true,
        ])->givePermissionTo($permissions);

        return $plain;
    }

    private function patchEvent(int $id, array $body, ?string $token = null)
    {
        return $this->withToken($token ?? $this->writeToken)->patchJson("/api/events/{$id}", $body);
    }

    public function test_show_returns_the_event_with_its_details(): void
    {
        $event = $this->withToken($this->token(['api:read-events']))
            ->getJson("/api/events/{$this->event->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('event');

        $this->assertSame($this->event->id, $event['id']);
        $this->assertSame('Smith Wedding', $event['title']);
        $this->assertSame('18:00', $event['start_time']);
        $this->assertSame('22:00', $event['end_time']);
        $this->assertSame('Suits', $event['attire']);
        $this->assertTrue($event['backline_provided']);
        $this->assertSame([['title' => 'Load In', 'time' => '2026-11-14 14:00', 'end' => null]], $event['timeline']);
        $this->assertSame('Sage', $event['wedding']['colors']);

        // Same shape the MCP get_event tool returns.
        $this->assertSame(
            json_decode(json_encode(app(BandEventsQuery::class)->formatDetail($this->event->fresh())), true),
            $event,
        );
    }

    public function test_show_is_band_scoped_and_needs_read_events(): void
    {
        $this->withToken($this->token(['api:read-bookings']))
            ->getJson("/api/events/{$this->event->id}")
            ->assertForbidden();

        $other = Bands::factory()->create();
        $this->withToken($this->token(['api:read-events'], $other))
            ->getJson("/api/events/{$this->event->id}")
            ->assertNotFound()
            ->assertJsonPath('message', 'Event not found or does not belong to your band')
            ->assertDontSee('Smith Wedding');
    }

    public function test_updates_venue_notes_attire_flags_and_timeline(): void
    {
        $response = $this->patchEvent($this->event->id, [
            'venue_name' => 'The Barn',
            'venue_address' => null,
            'notes' => 'Park behind the barn.',
            'attire' => 'All white',
            'outside' => true,
            'is_public' => true,
            'timeline' => [
                ['title' => 'Load In', 'time' => '15:00'],
                ['title' => 'Last Call', 'time' => '2026-11-15 00:30'],
                ['title' => 'Bouquet Toss', 'time' => null],
            ],
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Event updated successfully');

        $event = $response->json('event');
        $this->assertSame('The Barn', $event['venue_name']);
        $this->assertNull($event['venue_address']);
        $this->assertSame('Park behind the barn.', $event['notes']);
        $this->assertSame('All white', $event['attire']);
        $this->assertTrue($event['outside']);
        $this->assertTrue($event['is_public']);
        $this->assertTrue($event['backline_provided']);
        $this->assertNull($event['production_needed']);
        $this->assertSame('Smith Wedding', $event['title']);
        $this->assertSame([
            ['title' => 'Load In', 'time' => '2026-11-14 15:00', 'end' => null],
            ['title' => 'Last Call', 'time' => '2026-11-15 00:30', 'end' => null],
            ['title' => 'Bouquet Toss', 'time' => null, 'end' => null],
        ], $event['timeline']);

        // Same shape the MCP get_event tool returns.
        $this->assertSame(
            json_decode(json_encode(app(BandEventsQuery::class)->formatDetail($this->event->fresh())), true),
            $event,
        );

        $stored = $this->event->fresh()->additional_data;
        $this->assertSame('All white', $stored->attire);
        $this->assertTrue($stored->public);
        $this->assertSame('Sage', $stored->wedding->colors);
    }

    public function test_date_change_moves_the_timeline_and_new_timelines_use_the_new_date(): void
    {
        $this->patchEvent($this->event->id, ['date' => '2026-11-15'])->assertOk();
        $this->assertSame(['2026-11-15 14:00'], collect($this->event->fresh()->additional_data->times)->pluck('time')->all());

        $this->patchEvent($this->event->id, [
            'date' => '2026-11-16',
            'timeline' => [['title' => 'Load In', 'time' => '13:00'], ['title' => 'Late', 'time' => '2026-11-17 00:30']],
        ])->assertOk();

        $event = $this->event->fresh();
        $this->assertSame('2026-11-16', $event->date->format('Y-m-d'));
        $this->assertSame(['2026-11-16 13:00', '2026-11-17 00:30'], collect($event->additional_data->times)->pluck('time')->all());
    }

    public function test_timeline_item_ends_are_stored_and_read_back(): void
    {
        // An end that leaves a gap before the next item must survive, not be
        // dropped so the item runs on until the next one starts.
        $timeline = $this->patchEvent($this->event->id, [
            'timeline' => [
                ['title' => 'Load In', 'time' => '15:00', 'end' => '15:30'],
                ['title' => 'Soundcheck', 'time' => '17:00', 'end' => null],
                ['title' => 'Last Set', 'time' => '23:30', 'end' => '2026-11-15 00:30'],
            ],
        ])->assertOk()->json('event.timeline');

        $this->assertSame([
            ['title' => 'Load In', 'time' => '2026-11-14 15:00', 'end' => '2026-11-14 15:30'],
            ['title' => 'Soundcheck', 'time' => '2026-11-14 17:00', 'end' => null],
            ['title' => 'Last Set', 'time' => '2026-11-14 23:30', 'end' => '2026-11-15 00:30'],
        ], $timeline);

        $this->patchEvent($this->event->id, [
            'timeline' => [['title' => 'Load In', 'time' => '15:00', 'end' => '25:00']],
        ])->assertUnprocessable()->assertJsonValidationErrors('timeline.0.end');
    }

    public function test_wedding_details_are_merged(): void
    {
        $wedding = $this->patchEvent($this->event->id, [
            'wedding' => [
                'colors' => 'Navy and gold',
                'dances' => [['title' => 'First Dance', 'data' => 'Perfect'], ['title' => 'Money Dance']],
            ],
        ])->assertOk()->json('event.wedding');

        $this->assertTrue($wedding['onsite']);
        $this->assertSame('Navy and gold', $wedding['colors']);
        $this->assertSame([['title' => 'First Dance', 'data' => 'Perfect'], ['title' => 'Money Dance', 'data' => null]], $wedding['dances']);
    }

    public function test_band_event_venue_is_mirrored_onto_the_band_event(): void
    {
        $bandEvent = BandEvents::factory()->create(['band_id' => $this->band->id, 'venue_name' => 'Old Hall']);
        $event = Events::factory()->create([
            'eventable_type' => BandEvents::class,
            'eventable_id' => $bandEvent->id,
            'date' => '2026-12-01',
        ]);

        $this->patchEvent($event->id, ['venue_name' => 'New Hall'])
            ->assertOk()
            ->assertJsonPath('event.venue_name', 'New Hall');

        $this->assertSame('New Hall', $bandEvent->fresh()->venue_name);
    }

    public function test_clearing_a_band_events_venue_reads_as_cleared(): void
    {
        $bandEvent = BandEvents::factory()->create(['band_id' => $this->band->id, 'venue_name' => 'Old Hall']);
        $event = Events::factory()->create([
            'eventable_type' => BandEvents::class,
            'eventable_id' => $bandEvent->id,
            'date' => '2026-12-01',
            'venue_name' => 'Old Hall',
        ]);

        $this->patchEvent($event->id, ['venue_name' => null, 'venue_address' => null])
            ->assertOk()
            ->assertJsonPath('event.venue_name', null);

        // band_events.venue_name is NOT NULL: mirrored as '' so the event's
        // resolved venue doesn't fall back to the old name.
        $this->assertSame('', $bandEvent->fresh()->venue_name);
        $this->assertSame('', $event->fresh()->resolved_venue_name);
    }

    public function test_clearing_wedding_colors_with_null_reads_back_as_empty(): void
    {
        $this->patchEvent($this->event->id, ['wedding' => ['colors' => null]])
            ->assertOk()
            ->assertJsonPath('event.wedding.colors', '')
            ->assertJsonPath('event.wedding.onsite', true);
    }

    public function test_validation(): void
    {
        $this->patchEvent($this->event->id, ['title' => null])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->patchEvent($this->event->id, ['start_time' => '7pm'])->assertStatus(422)->assertJsonValidationErrors('start_time');
        $this->patchEvent($this->event->id, ['timeline' => [['title' => 'Load In', 'time' => 'TBD']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('timeline.0.time');
        $this->patchEvent($this->event->id, ['timeline' => [['time' => '15:00']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('timeline.0.title');

        $this->assertSame('Suits', $this->event->fresh()->additional_data->attire);
    }

    public function test_validation_checks_real_timeline_times_and_venue_address_length(): void
    {
        foreach (['2026-02-30 14:00', '24:00', '2026-11-14 9:00', '2026-11-14T14:00'] as $bad) {
            $this->patchEvent($this->event->id, ['timeline' => [['title' => 'Load In', 'time' => $bad]]])
                ->assertStatus(422)
                ->assertJsonValidationErrors('timeline.0.time');
        }

        $this->patchEvent($this->event->id, ['venue_address' => str_repeat('a', 256)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('venue_address');

        $this->assertSame('1 Old St', $this->event->fresh()->venue_address);
    }

    public function test_legacy_timeline_times_read_back_in_a_form_patch_accepts(): void
    {
        $this->event->update(['additional_data' => ['times' => [
            ['title' => 'Load In', 'time' => '2026-11-14T14:00'],
            ['title' => 'Soundcheck', 'time' => '2026-11-14 16:00:00'],
            ['title' => 'Ceremony', 'time' => 'TBD'],
        ]]]);

        $timeline = $this->withToken($this->token(['api:read-events']))
            ->getJson("/api/events/{$this->event->id}")
            ->assertOk()
            ->json('event.timeline');

        $this->assertSame([
            ['title' => 'Load In', 'time' => '2026-11-14 14:00', 'end' => null],
            ['title' => 'Soundcheck', 'time' => '2026-11-14 16:00', 'end' => null],
            ['title' => 'Ceremony', 'time' => null, 'end' => null],
        ], $timeline);

        // The read can be sent straight back.
        $this->patchEvent($this->event->id, ['timeline' => $timeline])
            ->assertOk()
            ->assertJsonPath('event.timeline', $timeline);
    }

    public function test_untimed_timeline_entries_stay_untimed_in_the_calendar_description(): void
    {
        $this->patchEvent($this->event->id, ['timeline' => [
            ['title' => 'Load In', 'time' => '15:00'],
            ['title' => 'Bouquet Toss', 'time' => null],
        ]])->assertOk();

        $description = \App\Formatters\CalendarEventFormatter::formatEventDescription($this->event->fresh());

        $this->assertStringContainsString('3:00 PM - Load In', $description);
        $this->assertStringContainsString('TBD - Bouquet Toss', $description);
    }

    public function test_notes_and_attire_are_sanitised_before_they_are_stored(): void
    {
        $event = $this->patchEvent($this->event->id, [
            'notes' => '<p>Load in <b>early</b></p><script>alert(1)</script><img src=x onerror="alert(2)"><a href="javascript:alert(3)">x</a>',
            'attire' => '<span onclick="alert(4)">All black</span>',
        ])->assertOk()->json('event');

        $stored = $this->event->fresh();
        foreach ([$stored->notes, $stored->additional_data->attire, $event['notes']] as $html) {
            $this->assertStringNotContainsStringIgnoringCase('script', $html);
            $this->assertStringNotContainsStringIgnoringCase('onerror', $html);
            $this->assertStringNotContainsStringIgnoringCase('onclick', $html);
            $this->assertStringNotContainsStringIgnoringCase('javascript:', $html);
        }
        $this->assertStringContainsString('<p>Load in <b>early</b></p>', $stored->notes);
        $this->assertSame('<span>All black</span>', $stored->additional_data->attire);
    }

    public function test_plain_text_notes_are_stored_unchanged(): void
    {
        $this->patchEvent($this->event->id, ['notes' => "Tom & Jerry <3\nPark in back", 'attire' => 'Black & white'])->assertOk();

        $stored = $this->event->fresh();
        $this->assertSame("Tom & Jerry <3\nPark in back", $stored->notes);
        $this->assertSame('Black & white', $stored->additional_data->attire);
    }

    public function test_null_bytes_in_timeline_times_are_a_validation_error(): void
    {
        // Mid-string: a trailing NUL is already removed by TrimStrings.
        $this->patchEvent($this->event->id, ['timeline' => [['title' => 'Load In', 'time' => '15:0' . "\0" . '0']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('timeline.0.time');
    }

    public function test_long_notes_with_markup_are_kept_whole_and_oversized_notes_rejected(): void
    {
        $notes = '<p>' . str_repeat('Load in through the side door. ', 1500) . '</p><p>The end.</p>';
        $this->assertGreaterThan(20_000, strlen($notes));

        $this->patchEvent($this->event->id, ['notes' => $notes])->assertOk();
        $this->assertStringEndsWith('<p>The end.</p>', $this->event->fresh()->notes);

        $this->patchEvent($this->event->id, ['notes' => str_repeat('a', 65536)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('notes');
    }

    public function test_attire_entities_are_decoded_on_read_and_round_trip(): void
    {
        $this->event->update(['additional_data' => ['attire' => '<p>Black &amp; white</p>']]);
        $token = $this->token(['api:read-events']);

        $attire = $this->withToken($token)->getJson("/api/events/{$this->event->id}")->json('event.attire');
        $this->assertSame('Black & white', $attire);

        $this->patchEvent($this->event->id, ['attire' => $attire])->assertOk();
        $this->assertSame('Black & white', $this->event->fresh()->additional_data->attire);
        $this->withToken($token)->getJson("/api/events/{$this->event->id}")->assertJsonPath('event.attire', 'Black & white');
    }

    public function test_requires_write_events_permission(): void
    {
        $this->patchEvent($this->event->id, ['attire' => 'Shorts'], $this->readToken)->assertForbidden();

        $this->assertSame('Suits', $this->event->fresh()->additional_data->attire);
    }

    public function test_other_bands_events_are_not_found(): void
    {
        $other = Bands::factory()->create();
        $otherToken = $this->token(['api:write-events'], $other);

        $this->patchEvent($this->event->id, ['attire' => 'Shorts'], $otherToken)
            ->assertNotFound()
            ->assertJsonPath('message', 'Event not found or does not belong to your band');

        $this->assertSame('Suits', $this->event->fresh()->additional_data->attire);
    }
}
