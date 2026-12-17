<?php

namespace App\Mcp\Tools;

use App\Services\BandApi\BandEventsQuery;
use App\Services\BandApi\BandEventsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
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
Updates one of the band's events (a booking's gig or a band event). Send only the fields to change; call get_event first to see the current values. Same rules as the developer API's PATCH /events/{id}. Requires events:write.

- `timeline` REPLACES the whole timeline: to add, change or remove one entry, send the full list from get_event with your edit. An entry's `time` is "HH:MM" on the event's date, or "YYYY-MM-DD HH:MM" for another day (e.g. an end time after midnight); null means no time yet. An entry's optional `end` (same formats) is when it finishes; keep it when sending the list back.
- Changing `date` moves the existing timeline with it. Changing `start_time`/`end_time` does not change the timeline; update its entries too if they should follow.
- `wedding` fields are merged: only the ones you send change. `dances` and `details` each replace their whole list.
- Booking price, status and contacts are booking fields: use update_booking.
TEXT)]
// Overwrites and clears fields and replaces the timeline: not additive-only.
#[IsDestructive]
#[IsIdempotent]
class UpdateEvent extends BandTool
{
    /** Every field this tool can change. */
    private const FIELDS = [
        'title', 'date', 'start_time', 'end_time', 'notes', 'venue_name', 'venue_address',
        'attire', 'is_public', 'outside', 'backline_provided', 'production_needed', 'timeline', 'wedding',
    ];

    public function schema(JsonSchema $schema): array
    {
        $titledEntry = fn (int $titleMax, string $titleHelp, string $dataHelp) => $schema->object([
            'title' => $schema->string()->max($titleMax)->description($titleHelp)->required(),
            'data' => $schema->string()->max(5000)->nullable()->description($dataHelp),
        ]);

        return [
            'band_id' => $this->bandIdSchema($schema),
            'event_id' => $schema->integer()->description('Event id (from list_events or get_booking).')->required(),
            'title' => $schema->string()->max(255)->nullable()->description('Event title (null leaves it unchanged).'),
            'date' => $schema->string()->format('date')->nullable()->description('Event date, YYYY-MM-DD. The timeline moves with it. Null leaves it unchanged.'),
            'start_time' => $schema->string()->pattern('^\d{2}:\d{2}$')->nullable()->description('Start time, 24-hour HH:MM (null leaves it unchanged).'),
            'end_time' => $schema->string()->pattern('^\d{2}:\d{2}$')->nullable()->description('End time, 24-hour HH:MM (null clears it). Earlier than start_time means it ends after midnight.'),
            'venue_name' => $schema->string()->max(255)->nullable()->description('Venue name (null clears it).'),
            'venue_address' => $schema->string()->max(255)->nullable()->description('Venue address (null clears it).'),
            'notes' => $schema->string()->max(BandEventsService::MAX_NOTES_LENGTH)->nullable()->description('Event notes shown to the band (null clears them). Replaces the existing notes: to add to them, send the old notes plus your addition.'),
            'attire' => $schema->string()->max(255)->nullable()->description('What the band wears, e.g. "All black, jackets" (null clears it).'),
            'is_public' => $schema->boolean()->nullable()->description('Show the event on the band\'s public calendar (null leaves it unchanged).'),
            'outside' => $schema->boolean()->nullable()->description('The performance is outdoors (null leaves it unchanged).'),
            'backline_provided' => $schema->boolean()->nullable()->description('The venue/client provides the backline (null leaves it unchanged).'),
            'production_needed' => $schema->boolean()->nullable()->description('The band must bring production (sound/lights) (null leaves it unchanged).'),
            'timeline' => $schema->array()
                ->items($schema->object([
                    'title' => $schema->string()->max(255)->description('What happens, e.g. "Load In", "Soundcheck", "Grand Entrance".')->required(),
                    'time' => $schema->string()->pattern('^(\d{4}-\d{2}-\d{2} )?\d{2}:\d{2}$')->nullable()->description('"HH:MM" on the event\'s date, or "YYYY-MM-DD HH:MM"; null if not set yet.'),
                    'end' => $schema->string()->pattern('^(\d{4}-\d{2}-\d{2} )?\d{2}:\d{2}$')->nullable()->description('When the item ends, same formats as time; null means it runs until the next item starts. Send back the end get_event returned, or it is cleared.'),
                ]))
                ->max(BandEventsService::MAX_TIMELINE_ENTRIES)
                ->nullable()
                ->description('The complete timeline; replaces the existing one. [] clears it; null leaves it unchanged.'),
            'wedding' => $schema->object([
                'onsite' => $schema->boolean()->nullable()->description('Ceremony is at the reception venue (null leaves it unchanged).'),
                'colors' => $schema->string()->max(1000)->nullable()->description('The couple\'s colors ("" clears them, null leaves them unchanged; read back as "" when unset).'),
                'dances' => $schema->array()
                    ->items($titledEntry(100, 'e.g. "First Dance", "Father Daughter Dance".', 'Song, or other details.'))
                    ->description('Special dances and toasts; replaces the existing list.'),
                'details' => $schema->array()
                    ->items($titledEntry(1000, 'The question or topic.', 'The answer.'))
                    ->description('Other wedding details as question/answer pairs; replaces the existing list.'),
            ])->nullable()->description('Wedding details; only the fields sent change. Null leaves them unchanged.'),
        ];
    }

    public function handle(Request $request, BandEventsQuery $events, BandEventsService $service): Response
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

        // Drop "unchanged" nulls before validating: the shared rules reject a
        // null for a field that can't be cleared.
        $arguments = $this->withoutUnchangedNulls(Arr::only($request->all(), self::FIELDS));

        if ($arguments === []) {
            return Response::error('Nothing to update: pass at least one field to change.');
        }

        $event = $service->update($event, Validator::validate($arguments, BandEventsService::updateRules()));

        return $this->json([
            'message' => 'Event updated successfully',
            'event' => $events->formatDetail($event),
        ]);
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
            fn ($value, string $field) => $value !== null || in_array($field, BandEventsService::CLEARABLE, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
