<?php

namespace Tests\Feature;

use App\Jobs\ProcessEventUpdated;
use App\Models\BandCalendars;
use App\Models\Bands;
use App\Models\Events;
use App\Models\EventTypes;
use App\Models\Rehearsal;
use App\Models\RehearsalSchedule;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MediaLibraryService;
use Google\Service\Calendar\Event as GoogleEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RehearsalCalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Bands $band;
    private EventTypes $eventType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->band = Bands::factory()->create();
        $this->band->owners()->create(['user_id' => $this->user->id]);
        $this->eventType = EventTypes::firstOrCreate(['name' => 'Rehearsal']);
    }

    private function schedule(array $attributes = []): RehearsalSchedule
    {
        return RehearsalSchedule::factory()->weekly()->create(
            ['band_id' => $this->band->id] + $attributes
        );
    }

    /** @return array{0: Rehearsal, 1: Events} */
    private function rehearsalWithEvent(RehearsalSchedule $schedule): array
    {
        $rehearsal = Rehearsal::factory()->create([
            'rehearsal_schedule_id' => $schedule->id,
            'band_id'               => $this->band->id,
            'notes'                 => 'Bring the PA',
        ]);
        $event = $rehearsal->events()->create([
            'key'           => (string) Str::uuid(),
            'title'         => 'Practice',
            'date'          => now()->addDays(5)->toDateString(),
            'start_time'    => '19:00',
            'event_type_id' => $this->eventType->id,
        ]);

        return [$rehearsal, $event];
    }

    private function mobile(): static
    {
        return $this->withToken($this->user->createToken('test-device')->plainTextToken);
    }

    private function openVirtual(RehearsalSchedule $schedule): TestResponse
    {
        $date = now()->addDays(12)->toDateString();

        return $this->mobile()
            ->getJson("/api/mobile/rehearsals/by-key/virtual-rehearsal-{$schedule->id}-{$date}")
            ->assertOk();
    }

    public function test_a_rehearsal_created_from_the_schedule_starts_at_its_default_time(): void
    {
        Queue::fake();

        $this->openVirtual($this->schedule(['default_time' => '18:30:00']))
            ->assertJsonPath('rehearsal.time', '18:30');

        $event = Events::where('eventable_type', Rehearsal::class)->sole();
        $this->assertStringContainsString('T18:30', $event->getGoogleCalendarStartTime()->getDateTime());
    }

    public function test_a_schedule_without_a_time_creates_the_rehearsal_at_the_time_it_was_listed_with(): void
    {
        Queue::fake();

        $this->openVirtual($this->schedule(['default_time' => null]))
            ->assertJsonPath('rehearsal.time', '19:00');
    }

    public function test_saving_notes_from_the_app_resyncs_the_calendar_entry(): void
    {
        [$rehearsal, $event] = $this->rehearsalWithEvent($this->schedule());
        Queue::fake();

        $this->mobile()
            ->patchJson("/api/mobile/rehearsals/{$rehearsal->id}/notes", ['notes' => 'Learn: September'])
            ->assertOk();

        Queue::assertPushed(ProcessEventUpdated::class, 1);
        Queue::assertPushed(
            ProcessEventUpdated::class,
            fn (ProcessEventUpdated $job) => $job->uniqueId() === "event-updated-{$event->id}",
        );
        $this->assertStringContainsString('Learn: September', $event->fresh()->getGoogleCalendarDescription());
    }

    public function test_saving_unchanged_notes_does_not_resync(): void
    {
        [$rehearsal] = $this->rehearsalWithEvent($this->schedule());
        Queue::fake();

        $this->mobile()
            ->patchJson("/api/mobile/rehearsals/{$rehearsal->id}/notes", ['notes' => 'Bring the PA'])
            ->assertOk();

        Queue::assertNotPushed(ProcessEventUpdated::class);
    }

    public function test_the_web_form_saves_the_start_time(): void
    {
        $schedule = $this->schedule();
        [$rehearsal, $event] = $this->rehearsalWithEvent($schedule);
        Queue::fake();
        $form = [
            'event_title' => 'Practice',
            'event_type_id' => $this->eventType->id,
            'event_date' => now()->addDays(5)->toDateString(),
            'event_time' => '20:15',
        ];

        $this->actingAs($this->user)
            ->put(route('rehearsals.update', [$this->band, $schedule, $rehearsal]), $form)
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertSame('20:15', $event->fresh()->start_time->format('H:i'));
    }

    public function test_the_web_form_creates_a_rehearsal_with_its_start_time(): void
    {
        Queue::fake();
        $this->mock(MediaLibraryService::class)
            ->shouldReceive('createEventFolder')->andReturn('events/practice');

        $this->actingAs($this->user)
            ->post(route('rehearsals.store', [$this->band, $this->schedule()]), [
                'event_title' => 'Practice',
                'event_type_id' => $this->eventType->id,
                'event_date' => now()->addDays(5)->toDateString(),
                'event_time' => '20:15',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $event = Events::where('eventable_type', Rehearsal::class)->sole();
        $this->assertSame('20:15', $event->start_time->format('H:i'));
    }

    public function test_songs_added_to_a_future_rehearsal_reach_google_calendar(): void
    {
        BandCalendars::create([
            'band_id' => $this->band->id,
            'calendar_id' => 'cal-1',
            'type' => 'event',
        ]);
        $google = $this->mock(GoogleCalendarService::class);
        $google->shouldReceive('insertEvent')->once()
            ->withArgs(fn (string $calendarId, GoogleEvent $entry) => $calendarId === 'cal-1'
                && str_contains($entry->getStart()->getDateTime(), 'T18:30'))
            ->andReturn(new GoogleEvent(['id' => 'g-1']));
        $google->shouldReceive('updateEvent')->once()
            ->withArgs(fn (string $calendarId, string $googleId, GoogleEvent $entry) => $googleId === 'g-1'
                && str_contains($entry->getDescription(), 'Learn: September')
                && str_contains($entry->getStart()->getDateTime(), 'T18:30'))
            ->andReturn(new GoogleEvent(['id' => 'g-1']));

        $id = $this->openVirtual($this->schedule(['default_time' => '18:30:00']))->json('rehearsal.id');

        $this->mobile()
            ->patchJson("/api/mobile/rehearsals/{$id}/notes", ['notes' => 'Learn: September'])
            ->assertOk();
    }
}
