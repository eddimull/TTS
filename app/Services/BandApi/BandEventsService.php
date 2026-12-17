<?php

namespace App\Services\BandApi;

use App\Models\BandEvents;
use App\Models\Events;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Event writes in the developer API's shape, shared by the REST endpoint
 * (`PATCH /events/{id}`) and the MCP `update_event` tool. Reads live in
 * {@see BandEventsQuery}.
 *
 * Writes the same columns and additional_data keys as the web and mobile
 * event editors, so events edited here look the same in every app.
 */
class BandEventsService
{
    /** Columns on the events row. */
    private const COLUMNS = ['title', 'date', 'start_time', 'end_time', 'notes', 'venue_name', 'venue_address'];

    /** Request field => additional_data key, for the boolean flags. */
    private const FLAGS = [
        'is_public' => 'public',
        'outside' => 'outside',
        'backline_provided' => 'backline_provided',
        'production_needed' => 'production_needed',
    ];

    /** Fields where null clears the value. */
    public const CLEARABLE = ['end_time', 'notes', 'venue_name', 'venue_address', 'attire'];

    public const MAX_TIMELINE_ENTRIES = 50;

    /** Longest notes accepted, in characters. */
    public const MAX_NOTES_LENGTH = 65535;

    /** Fields the web app renders as HTML (v-html), sanitised before they're stored. */
    private const HTML_FIELDS = ['notes', 'attire'];

    /** A timeline entry's time: "HH:MM" (on the event's date) or "YYYY-MM-DD HH:MM". */
    private const TIMELINE_TIME_FORMATS = ['H:i', 'Y-m-d H:i'];

    /**
     * Whether a timeline time is a real "HH:MM" or "YYYY-MM-DD HH:MM" (so
     * 2026-02-30 14:00 or 24:00 is rejected, not just its shape checked).
     */
    public static function isTimelineTime(mixed $value): bool
    {
        // createFromFormat() throws on a null byte rather than returning false.
        if (! is_string($value) || str_contains($value, "\0")) {
            return false;
        }

        foreach (self::TIMELINE_TIME_FORMATS as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $value);

            if ($parsed && $parsed->format($format) === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public static function updateRules(): array
    {
        return [
            'title' => 'sometimes|required|string|max:255',
            'date' => 'sometimes|required|date_format:Y-m-d',
            'start_time' => 'sometimes|required|date_format:H:i',
            'end_time' => 'sometimes|nullable|date_format:H:i',
            'venue_name' => 'sometimes|nullable|string|max:255',
            'venue_address' => 'sometimes|nullable|string|max:255',
            'notes' => 'sometimes|nullable|string|max:' . self::MAX_NOTES_LENGTH,
            'attire' => 'sometimes|nullable|string|max:255',
            'is_public' => 'sometimes|required|boolean',
            'outside' => 'sometimes|required|boolean',
            'backline_provided' => 'sometimes|required|boolean',
            'production_needed' => 'sometimes|required|boolean',
            'timeline' => 'sometimes|present|array|max:' . self::MAX_TIMELINE_ENTRIES,
            'timeline.*' => 'array',
            'timeline.*.title' => 'required|string|max:255',
            'timeline.*.time' => ['nullable', function (string $attribute, mixed $value, \Closure $fail) {
                if (! self::isTimelineTime($value)) {
                    $fail('The :attribute must be a time as HH:MM or YYYY-MM-DD HH:MM.');
                }
            }],
            // When the item ends; null runs it until the next item starts.
            'timeline.*.end' => ['nullable', function (string $attribute, mixed $value, \Closure $fail) {
                if (! self::isTimelineTime($value)) {
                    $fail('The :attribute must be a time as HH:MM or YYYY-MM-DD HH:MM.');
                }
            }],
            'wedding' => 'sometimes|required|array',
            'wedding.onsite' => 'sometimes|nullable|boolean',
            'wedding.colors' => 'sometimes|nullable|string|max:1000',
            'wedding.dances' => 'sometimes|array',
            'wedding.dances.*.title' => 'required|string|max:100',
            'wedding.dances.*.data' => 'nullable|string|max:5000',
            'wedding.details' => 'sometimes|array',
            'wedding.details.*.title' => 'required|string|max:1000',
            'wedding.details.*.data' => 'nullable|string|max:5000',
        ];
    }

    /**
     * Make notes/attire safe to render as HTML: the web app shows them with
     * v-html, and API and MCP input may carry text copied from client emails.
     * Formatting (paragraphs, lists, bold, http(s)/mailto/tel links) is kept;
     * scripts, event handlers, styles, iframes and javascript: URLs are not.
     *
     * Text without markup is returned unchanged rather than entity-encoded,
     * since the mobile app shows these fields as plain text ("Tom & Jerry"
     * must not become "Tom &amp; Jerry").
     */
    public static function sanitizeHtml(string $value): string
    {
        if (! preg_match('/<[a-z!\/?]/i', $value)) {
            return $value;
        }

        static $sanitizer;
        $sanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig())
                ->allowSafeElements()
                // The sanitizer silently truncates input over its limit
                // (20,000 bytes by default); length is bounded by validation.
                ->withMaxInputLength(-1)
                ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
                ->allowRelativeLinks(false)
                ->allowMediaSchemes(['https'])
                ->allowRelativeMedias(false)
                ->forceAttribute('a', 'rel', 'noopener noreferrer'),
        );

        return trim($sanitizer->sanitize($value));
    }

    /**
     * Apply a validated {@see updateRules()} payload; only the keys present
     * change. `timeline` replaces the whole list, `wedding` is merged key by
     * key (its `dances`/`details` lists are replaced). A date change moves the
     * existing timeline with the event ({@see Events::reanchorTimelineToDateChange()}),
     * and bare "HH:MM" timeline times are stored on the event's final date.
     *
     * @param  array<string, mixed>  $validated
     */
    public function update(Events $event, array $validated): Events
    {
        $validated = Arr::only($validated, array_keys(self::updateRules()));

        foreach (self::HTML_FIELDS as $field) {
            if (isset($validated[$field])) {
                $validated[$field] = self::sanitizeHtml($validated[$field]);
            }
        }

        return DB::transaction(function () use ($event, $validated) {
            // additional_data is read, merged and written back whole: re-read
            // the row under a lock so a concurrent update to another field of
            // the same event isn't overwritten with a stale copy.
            $event = Events::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            $event->fill(Arr::only($validated, self::COLUMNS));

            // Saving a date change re-anchors the stored timeline to the new
            // date. A new timeline is already anchored to the final date, so
            // save the date on its own first or it would be shifted again.
            if (array_key_exists('timeline', $validated) && $event->isDirty('date')) {
                $event->save();
            }

            $additionalData = $event->additional_data ?? new \stdClass();

            if (array_key_exists('attire', $validated)) {
                $additionalData->attire = $validated['attire'];
            }

            foreach (self::FLAGS as $field => $key) {
                if (array_key_exists($field, $validated)) {
                    $additionalData->$key = (bool) $validated[$field];
                }
            }

            if (array_key_exists('timeline', $validated)) {
                $additionalData->times = $this->anchorTimeline($event, $validated['timeline']);
            }

            if (array_key_exists('wedding', $validated)) {
                $this->mergeWedding($additionalData, $validated['wedding']);
            }

            if (array_diff(array_keys($validated), self::COLUMNS) !== []) {
                $event->additional_data = $additionalData;
            }

            $event->save();

            $this->mirrorVenue($event, $validated);

            return $event->refresh();
        });
    }

    /**
     * Store times as 'Y-m-d H:i' (as generated at booking creation),
     * anchoring bare "HH:MM" times to the event's date. An entry's `end` is
     * stored the same way, and only when it has one.
     *
     * @param  list<array{title: string, time?: string|null, end?: string|null}>  $timeline
     * @return list<array{title: string, time: string|null, end?: string}>
     */
    private function anchorTimeline(Events $event, array $timeline): array
    {
        $date = $event->date->format('Y-m-d');
        $anchor = fn (?string $time) => $time !== null && preg_match('/^\d{2}:\d{2}$/', $time)
            ? "{$date} {$time}"
            : $time;

        return array_values(array_map(function (array $entry) use ($anchor) {
            $row = ['title' => $entry['title'], 'time' => $anchor($entry['time'] ?? null)];
            if (! empty($entry['end'])) {
                $row['end'] = $anchor($entry['end']);
            }

            return $row;
        }, $timeline));
    }

    /**
     * @param  array<string, mixed>  $wedding
     */
    private function mergeWedding(\stdClass $additionalData, array $wedding): void
    {
        if (! isset($additionalData->wedding) || ! is_object($additionalData->wedding)) {
            $additionalData->wedding = new \stdClass();
        }

        if (array_key_exists('onsite', $wedding)) {
            $additionalData->wedding->onsite = $wedding['onsite'] === null ? null : (bool) $wedding['onsite'];
        }

        // Stored (and read back) as a string, as the web and mobile editors
        // do: null and "" both clear the colors.
        if (array_key_exists('colors', $wedding)) {
            $additionalData->wedding->colors = (string) ($wedding['colors'] ?? '');
        }

        foreach (['dances', 'details'] as $list) {
            if (array_key_exists($list, $wedding)) {
                $additionalData->wedding->$list = array_values(array_map(
                    fn (array $item) => ['title' => $item['title'], 'data' => $item['data'] ?? null],
                    $wedding[$list],
                ));
            }
        }
    }

    /**
     * Band events still carry their own venue columns, and the event's
     * resolved venue falls back to them: keep them in step (as the mobile
     * editor does) so an update or a clear isn't masked by the old value.
     *
     * @param  array<string, mixed>  $validated
     */
    private function mirrorVenue(Events $event, array $validated): void
    {
        $eventable = $event->eventable;
        $venue = Arr::only($validated, ['venue_name', 'venue_address']);

        // Only legacy band events: a booking's venue lives on its events.
        if (! $eventable instanceof BandEvents || $venue === []) {
            return;
        }

        // A clear is mirrored as '' rather than null: band_events.venue_name
        // is NOT NULL, and '' still stops the resolved venue falling back.
        $mirror = array_map(
            fn ($value) => $value ?? '',
            array_filter($venue, fn (string $field) => $eventable->isFillable($field), ARRAY_FILTER_USE_KEY),
        );

        if ($mirror !== []) {
            $eventable->update($mirror);
        }
    }
}
