<?php

namespace App\Services\BandApi;

use App\Models\BandEvents;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Events;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A band's events — from bookings and legacy band events (polymorphic) — in
 * the developer API's `/events` row shape. Shared by the REST endpoint and the
 * MCP event tools. Writes live in {@see BandEventsService}.
 */
class BandEventsQuery
{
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
     * details the web and mobile editors keep in additional_data. This is the
     * shape {@see BandEventsService::update()} accepts back.
     *
     * @return array<string, mixed>
     */
    public function formatDetail(Events $event): array
    {
        $data = $event->additional_data;
        $flag = fn (string $key) => isset($data->$key) ? (bool) $data->$key : null;
        $titled = fn ($items) => collect(is_array($items) ? $items : [])
            ->map(fn ($item) => ['title' => (string) ($item->title ?? ''), 'data' => $item->data ?? null])
            ->values()
            ->all();

        $wedding = null;
        if (isset($data->wedding) && is_object($data->wedding)) {
            $w = $data->wedding;
            $wedding = [
                'onsite' => isset($w->onsite) ? (bool) $w->onsite : null,
                'colors' => isset($w->colors) && is_scalar($w->colors) ? (string) $w->colors : '',
                'dances' => $titled($w->dances ?? []),
                'details' => $titled($w->details ?? []),
            ];
        }

        return [
            ...$this->format($event),
            'start_time' => $event->start_time?->format('H:i'),
            'end_time' => $event->end_time?->format('H:i'),
            // Plain text: decode entities left by strip_tags() ("Black &amp; white").
            'attire' => ! empty($data->attire) && is_string($data->attire)
                ? trim(html_entity_decode(strip_tags($data->attire), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : null,
            'outside' => $flag('outside'),
            'backline_provided' => $flag('backline_provided'),
            'production_needed' => $flag('production_needed'),
            'timeline' => collect(isset($data->times) && is_array($data->times) ? $data->times : [])
                ->map(fn ($entry) => [
                    'title' => (string) ($entry->title ?? ''),
                    'time' => $this->timelineTime($entry->time ?? null),
                    'end' => $this->timelineTime($entry->end ?? null),
                ])
                ->sortBy(fn (array $entry) => $entry['time'] ?? '9999') // untimed entries last
                ->values()
                ->all(),
            'wedding' => $wedding,
        ];
    }

    /**
     * A stored timeline time in the form {@see BandEventsService::update()}
     * accepts back ("YYYY-MM-DD HH:MM" or "HH:MM"), so a read can be edited
     * and sent back as-is. Older rows may hold "2026-11-14T14:00" or seconds;
     * markers such as "TBD" mean no time yet and read as null.
     */
    private function timelineTime(mixed $time): ?string
    {
        if (! is_string($time)) {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $time, $matches)) {
            $time = "{$matches[1]} {$matches[2]}";
        }

        return BandEventsService::isTimelineTime($time) ? $time : null;
    }
}
