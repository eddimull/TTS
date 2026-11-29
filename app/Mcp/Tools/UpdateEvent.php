<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Mobile\UpdateEventRequest;
use App\Models\Events;
use App\Services\BandApi\BandEventsQuery;
use App\Services\Mobile\EventDataService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_event')]
#[Title('Update an event')]
#[Description(<<<'TEXT'
Updates one of the band's events (a booking's gig or a band event) the same way the TTS mobile app's event editor does. Send only the fields to change; call get_event first to see the current values.

- `timeline` REPLACES the whole timeline: to add, change or remove one entry, send the full list from get_event with your edit. An entry's `time` is "HH:MM" on the event's date, or "YYYY-MM-DD HH:MM" for another day (e.g. an end time after midnight); null means no time yet.
- Changing `date` moves the existing timeline with it. Changing `start_time`/`end_time` does not change the timeline; update its entries too if they should follow.
- `wedding` fields are merged: only the ones you send change. `dances` and `details` each replace their whole list.
- Booking price, status and contacts are booking fields: use update_booking. Requires events:write.
TEXT)]
#[IsDestructive(false)]
#[IsIdempotent]
class UpdateEvent extends BandTool
{
    /** Fields that may be explicitly cleared with null; other nulls mean "unchanged". */
    private const CLEARABLE = ['notes', 'venue_name', 'venue_address', 'attire', 'end_time'];

    /** Every field this tool can change. */
    private const FIELDS = [
        'title', 'date', 'start_time', 'end_time', 'notes', 'venue_name', 'venue_address',
        'attire', 'is_public', 'outside', 'backline_provided', 'production_needed', 'timeline', 'wedding',
    ];

    private const MAX_TIMELINE_ENTRIES = 50;

    public function schema(JsonSchema $schema): array
    {
        $titledEntry = fn (int $titleMax, string $titleHelp, string $dataHelp) => $schema->object([
            'title' => $schema->string()->max($titleMax)->description($titleHelp)->required(),
            'data' => $schema->string()->max(5000)->nullable()->description($dataHelp),
        ]);

        return [
            'band_id' => $this->bandIdSchema($schema),
            'event_id' => $schema->integer()->description('Event id (from list_events or get_booking).')->required(),
            'title' => $schema->string()->max(255)->description('Event title.'),
            'date' => $schema->string()->format('date')->description('Event date, YYYY-MM-DD. The timeline moves with it.'),
            'start_time' => $schema->string()->pattern('^\d{2}:\d{2}$')->description('Start time, 24-hour HH:MM.'),
            'end_time' => $schema->string()->pattern('^\d{2}:\d{2}$')->nullable()->description('End time, 24-hour HH:MM (null clears it). Earlier than start_time means it ends after midnight.'),
            'venue_name' => $schema->string()->max(255)->nullable()->description('Venue name (null clears it).'),
            'venue_address' => $schema->string()->max(255)->nullable()->description('Venue address (null clears it).'),
            'notes' => $schema->string()->nullable()->description('Event notes shown to the band (null clears them). Replaces the existing notes: to add to them, send the old notes plus your addition.'),
            'attire' => $schema->string()->max(255)->nullable()->description('What the band wears, e.g. "All black, jackets" (null clears it).'),
            'is_public' => $schema->boolean()->description('Show the event on the band\'s public calendar.'),
            'outside' => $schema->boolean()->description('The performance is outdoors.'),
            'backline_provided' => $schema->boolean()->description('The venue/client provides the backline.'),
            'production_needed' => $schema->boolean()->description('The band must bring production (sound/lights).'),
            'timeline' => $schema->array()
                ->items($schema->object([
                    'title' => $schema->string()->max(255)->description('What happens, e.g. "Load In", "Soundcheck", "Grand Entrance".')->required(),
                    'time' => $schema->string()->pattern('^(\d{4}-\d{2}-\d{2} )?\d{2}:\d{2}$')->nullable()->description('"HH:MM" on the event\'s date, or "YYYY-MM-DD HH:MM"; null if not set yet.'),
                ]))
                ->max(self::MAX_TIMELINE_ENTRIES)
                ->description('The complete timeline; replaces the existing one.'),
            'wedding' => $schema->object([
                'onsite' => $schema->boolean()->nullable()->description('Ceremony is at the reception venue.'),
                'colors' => $schema->string()->max(1000)->nullable()->description('The couple\'s colors ("" clears them).'),
                'dances' => $schema->array()
                    ->items($titledEntry(100, 'e.g. "First Dance", "Father Daughter Dance".', 'Song, or other details.'))
                    ->description('Special dances and toasts; replaces the existing list.'),
                'details' => $schema->array()
                    ->items($titledEntry(1000, 'The question or topic.', 'The answer.'))
                    ->description('Other wedding details as question/answer pairs; replaces the existing list.'),
            ])->description('Wedding details; only the fields sent change.'),
        ];
    }

    public function handle(Request $request, BandEventsQuery $events, EventDataService $eventData): Response
    {
        $band = $this->band($request);
        if ($band instanceof Response) {
            return $band;
        }

        $request->validate(['event_id' => 'required|integer']);

        $event = $events->find($band, $request->get('event_id'));

        if (! $event) {
            return Response::error("Event {$request->get('event_id')} not found in {$band->name}.");
        }

        // Drop "unchanged" nulls before validating: the mobile editor's rules
        // (e.g. `sometimes|string`) reject a null that only means "leave it".
        $validated = Arr::only(
            Validator::validate($this->withoutUnchangedNulls(Arr::only($request->all(), self::FIELDS)), $this->rules()),
            self::FIELDS,
        );

        if ($validated === []) {
            return Response::error('Nothing to update: pass at least one field to change.');
        }

        // Apply the timeline after any date change: the date change re-anchors
        // the existing timeline, and new entries are anchored to the final date.
        $timeline = Arr::pull($validated, 'timeline');

        DB::transaction(function () use ($eventData, $event, $validated, $timeline) {
            if ($validated !== []) {
                $eventData->updateEvent($event, new HttpRequest($validated));
            }

            if ($timeline !== null) {
                $eventData->updateEvent($event, new HttpRequest(['timeline' => $this->anchorTimeline($event, $timeline)]));
            }
        });

        return $this->json([
            'message' => 'Event updated successfully',
            'event' => $events->formatDetail($event->refresh()),
        ]);
    }

    /**
     * The mobile event editor's rules, minus fields this tool doesn't expose,
     * with stricter timeline times.
     *
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $rules = Arr::except((new UpdateEventRequest())->rules(), ['price', 'lodging', 'lodging.*.title', 'lodging.*.type', 'lodging.*.data']);

        return [
            ...$rules,
            'timeline' => 'sometimes|array|max:' . self::MAX_TIMELINE_ENTRIES,
            'timeline.*.time' => ['nullable', 'string', 'regex:/^(\d{4}-\d{2}-\d{2} )?([01]\d|2[0-3]):[0-5]\d$/'],
        ];
    }

    /**
     * Tool arguments may carry explicit nulls for fields the client isn't
     * changing: drop them, except where null deliberately clears a value.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function withoutUnchangedNulls(array $arguments): array
    {
        if (isset($arguments['wedding']) && is_array($arguments['wedding'])) {
            $arguments['wedding'] = array_filter($arguments['wedding'], fn ($value) => $value !== null);

            if ($arguments['wedding'] === []) {
                unset($arguments['wedding']);
            }
        }

        return array_filter(
            $arguments,
            fn ($value, string $field) => $value !== null || in_array($field, self::CLEARABLE, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Store timeline times as 'Y-m-d H:i' (as generated at booking creation),
     * anchoring bare "HH:MM" times to the event's date.
     *
     * @param  list<array{title: string, time?: string|null}>  $timeline
     * @return list<array{title: string, time: string|null}>
     */
    private function anchorTimeline(Events $event, array $timeline): array
    {
        $date = $event->date->format('Y-m-d');

        return array_map(fn (array $entry) => [
            'title' => $entry['title'],
            'time' => isset($entry['time']) && preg_match('/^\d{2}:\d{2}$/', $entry['time'])
                ? "{$date} {$entry['time']}"
                : ($entry['time'] ?? null),
        ], $timeline);
    }
}
