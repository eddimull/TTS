<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\BandApi\BandEventsQuery;
use App\Services\BandApi\BandEventsService;
use App\Services\BandApi\DateFilters;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class EventsController extends Controller
{
    #[OA\Get(
        path: '/events',
        operationId: 'listEvents',
        summary: 'List events',
        description: "Returns events for the authenticated band from **both** bookings and legacy band events (polymorphic). Results are ordered by date ascending, then time ascending.\n\n**Required permission:** `api:read-events`",
        security: [['BearerToken' => []]],
        tags: ['Events'],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'Exact date match (YYYY-MM-DD)', schema: new OA\Schema(type: 'string', format: 'date', example: '2025-06-14')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'Start of date range, inclusive (YYYY-MM-DD)', schema: new OA\Schema(type: 'string', format: 'date', example: '2025-06-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'End of date range, inclusive (YYYY-MM-DD)', schema: new OA\Schema(type: 'string', format: 'date', example: '2025-06-30')),
            new OA\Parameter(name: 'before', in: 'query', required: false, description: 'Exclusive upper-bound date (YYYY-MM-DD)', schema: new OA\Schema(type: 'string', format: 'date', example: '2025-07-01')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'Exclusive lower-bound date (YYYY-MM-DD)', schema: new OA\Schema(type: 'string', format: 'date', example: '2025-05-31')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Success',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'band', ref: '#/components/schemas/BandSummary'),
                    new OA\Property(property: 'events', type: 'array', items: new OA\Items(ref: '#/components/schemas/Event')),
                    new OA\Property(property: 'total', type: 'integer', example: 8),
                    new OA\Property(property: 'filters', ref: '#/components/schemas/AppliedFilters'),
                ]),
            ),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/ErrorUnauthorized')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorForbidden')),
        ],
    )]
    public function index(Request $request, BandEventsQuery $eventsQuery)
    {
        $band = $request->input('authenticated_band');

        if (!$band) {
            return response()->json([
                'error' => 'Band not found',
                'message' => 'Unable to identify band from API token'
            ], 400);
        }

        $filters = $request->validate(DateFilters::rules());

        $events = $eventsQuery->forBand($band, $filters);

        $response = [
            'success' => true,
            'band' => [
                'id' => $band->id,
                'name' => $band->name,
            ],
            'events' => $events,
            'total' => $events->count(),
        ];

        // Include filter information in response if any filters were applied
        if ($applied = DateFilters::applied($filters)) {
            $response['filters'] = $applied;
        }

        return response()->json($response);
    }

    #[OA\Get(
        path: '/events/{id}',
        operationId: 'getEvent',
        summary: 'Get an event',
        description: "Returns one of the band's events (from a booking or a legacy band event) with all of its details: the `/events` row plus start/end time, attire, the outside/backline/production flags, the timeline and wedding details. This is the shape `PATCH /events/{id}` accepts and returns. Returns 404 if the event does not exist or does not belong to the authenticated band.\n\n**Required permission:** `api:read-events`",
        security: [['BearerToken' => []]],
        tags: ['Events'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Event ID', schema: new OA\Schema(type: 'integer', example: 101)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Success',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'event', ref: '#/components/schemas/EventDetail'),
                ]),
            ),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/ErrorUnauthorized')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorForbidden')),
            new OA\Response(response: 404, description: 'Not Found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorNotFound')),
        ],
    )]
    public function show(Request $request, $id, BandEventsQuery $eventsQuery)
    {
        $event = $eventsQuery->find($request->input('authenticated_band'), $id);

        if (!$event) {
            return $this->notFound();
        }

        return response()->json([
            'success' => true,
            'event' => $eventsQuery->formatDetail($event),
        ]);
    }

    #[OA\Patch(
        path: '/events/{id}',
        operationId: 'updateEvent',
        summary: 'Partially update an event',
        description: "Partial update of one of the band's events (from a booking or a legacy band event): send only the fields you want to change. `null` clears `end_time`, `notes`, `venue_name`, `venue_address` and `attire`.\n\n`timeline` replaces the whole timeline; an entry's `time` is `HH:MM` (on the event's date) or `YYYY-MM-DD HH:MM`, and its optional `end` (same formats; `null` runs it until the next item) is when it finishes. Changing `date` moves the existing timeline with the event. `wedding` is merged key by key; its `dances` and `details` lists are replaced. Booking fields (price, status, contacts) are changed through `/bookings/{id}`. Markup in `notes` and `attire` is sanitised before it is stored (scripts, event handlers, iframes and `javascript:` URLs are removed); plain text is stored as sent.\n\n**Required permission:** `api:write-events`",
        security: [['BearerToken' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventWriteBody')),
        tags: ['Events'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Event ID', schema: new OA\Schema(type: 'integer', example: 101)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Event updated',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'message', type: 'string', example: 'Event updated successfully'),
                    new OA\Property(property: 'event', ref: '#/components/schemas/EventDetail'),
                ]),
            ),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/ErrorUnauthorized')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/ErrorForbidden')),
            new OA\Response(response: 404, description: 'Not Found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorNotFound')),
            new OA\Response(response: 422, description: 'Validation failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorValidation')),
        ],
    )]
    public function update(Request $request, $id, BandEventsQuery $eventsQuery, BandEventsService $events)
    {
        $band = $request->input('authenticated_band');

        $event = $eventsQuery->find($band, $id);

        if (!$event) {
            return $this->notFound();
        }

        $event = $events->update($event, $request->validate(BandEventsService::updateRules()));

        return response()->json([
            'success' => true,
            'message' => 'Event updated successfully',
            'event' => $eventsQuery->formatDetail($event),
        ]);
    }

    private function notFound()
    {
        return response()->json([
            'error' => 'Not Found',
            'message' => 'Event not found or does not belong to your band',
        ], 404);
    }
}
