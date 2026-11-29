<?php

namespace App\Services\BandApi;

use App\Models\BandEvents;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Events;
use App\Services\Mobile\EventDataService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * A band's events — from bookings and legacy band events (polymorphic) — in
 * the developer API's `/events` row shape. Shared by the REST endpoint and the
 * MCP event tools (`list_events`, `get_event`, `update_event`).
 */
class BandEventsQuery
{
    public function __construct(
        private EventDataService $eventData,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  validated {@see DateFilters::rules()} input
     * @return Collection<int, array<string, mixed>>
     */
    public function forBand(Bands $band, array $filters = []): Collection
    {
        $query = $this->query($band);

        foreach (DateFilters::constraints($filters) as [$operator, $value]) {
            $query->whereDate('date', $operator, $value);
        }

        return $query->orderBy('date', 'asc')
            ->orderBy('start_time', 'asc')
            ->get()
            ->map(fn (Events $event) => $this->format($event));
    }

    /**
     * One of the band's events (from a booking or a legacy band event) by id,
     * or null when it doesn't exist or belongs to another band.
     */
    public function find(Bands $band, mixed $eventId): ?Events
    {
        return $this->query($band)->whereKey($eventId)->first();
    }

    /**
     * @return Builder<Events>
     */
    private function query(Bands $band): Builder
    {
        return Events::where(function ($query) use ($band) {
            $query->where(function ($q) use ($band) {
                // Events from bookings
                $q->where('eventable_type', Bookings::class)
                    ->whereHas('eventable', function ($bookingQuery) use ($band) {
                        $bookingQuery->where('band_id', $band->id);
                    });
            })->orWhere(function ($q) use ($band) {
                // Events from band_events
                $q->where('eventable_type', BandEvents::class)
                    ->whereHas('eventable', function ($bandEventQuery) use ($band) {
                        $bandEventQuery->where('band_id', $band->id);
                    });
            });
        })->with(['eventable', 'type']);
    }

    /**
     * @return array<string, mixed>
     */
    public function format(Events $event): array
    {
        $date = is_string($event->date) ? $event->date : $event->date->format('Y-m-d');
        $time = null;

        if ($event->start_time) {
            $time = $event->start_time->format('H:i');
        }

        return [
            'id' => $event->id,
            'title' => $event->title,
            'date' => $date,
            'time' => $time,
            'start_datetime' => $event->startDateTime,
            'end_datetime' => $event->endDateTime,
            'event_type' => $event->type?->name,
            'event_type_id' => $event->event_type_id,
            'eventable_type' => class_basename($event->eventable_type),
            'eventable_id' => $event->eventable_id,
            'venue_name' => $event->venue_name,
            'venue_address' => $event->venue_address,
            'status' => $event->eventable?->status ?? null,
            'price' => $event->eventable?->price ?? null,
            'notes' => $event->notes,
            'is_public' => isset($event->additional_data->public)
                && in_array($event->additional_data->public, [1, true, '1', 'true'], true),
        ];
    }

    /**
     * One event in full: the {@see format()} row plus its end time and the
     * details kept in additional_data (timeline, attire, outdoor/backline/
     * production flags, lodging, performance and wedding details).
     *
     * @return array<string, mixed>
     */
    public function formatDetail(Events $event): array
    {
        $details = $this->eventData->parseAdditionalData($event->additional_data);

        return [
            ...$this->format($event),
            'end_time' => $event->end_time?->format('H:i'),
            // format() already derives is_public as a strict boolean.
            ...Arr::except($details, ['is_public']),
        ];
    }
}
