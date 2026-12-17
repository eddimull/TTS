<?php

namespace App\Mcp\Tools;

use App\Services\BandApi\BandEventsQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_event')]
#[Title('Get an event')]
#[Description('Gets one of the band\'s events by id (from list_events, or a booking\'s events in get_booking) with all of its details: date, start/end time, venue, notes, the timeline (load in, soundcheck, ceremony, ...; times are "YYYY-MM-DD HH:MM", or "HH:MM" on the event\'s date for older entries, or null when not set; the same formats update_event accepts; an entry\'s `end` is when it finishes, null when it runs until the next item), attire, outside/backline_provided/production_needed flags and wedding details (onsite, dances, colors, details). Same data as the developer API\'s GET /events/{id}. Requires events:read.')]
#[IsReadOnly]
#[IsIdempotent]
class GetEvent extends BandTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'band_id' => $this->bandIdSchema($schema),
            'event_id' => $schema->integer()->description('Event id.')->required(),
        ];
    }

    public function handle(Request $request, BandEventsQuery $events): Response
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

        return $this->json(['event' => $events->formatDetail($event)]);
    }
}
