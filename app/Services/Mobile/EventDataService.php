<?php

namespace App\Services\Mobile;

use App\Models\BandEvents;
use App\Models\Bookings;
use App\Models\EventAttachment;
use App\Models\EventMember;
use App\Models\Events;
use App\Models\MediaFile;
use App\Models\RosterSlot;
use App\Models\User;
use App\Services\MediaLibraryService;
use App\Services\UserEventsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class EventDataService
{
    public function __construct(
        private readonly MediaLibraryService $mediaService,
        private readonly LodgingService $lodgingService,
    ) {
    }

    /**
     * Compute 'none' | 'red' | 'yellow' | 'green' roster status from a flat
     * collection of member arrays (each must have is_filled / is_sub keys).
     */
    public function rosterStatus(Collection $members): string
    {
        $total    = $members->count();
        $unfilled = $members->filter(fn ($m) => !($m['is_filled'] ?? false))->count();
        $subs     = $members->filter(fn ($m) => $m['is_sub'] ?? false)->count();

        return match (true) {
            $total === 0   => 'none',
            $unfilled > 0  => 'red',
            $subs > 0      => 'yellow',
            default        => 'green',
        };
    }

    /**
     * Same as rosterStatus() but works on raw EventMember model rows (from the
     * list query) where we only have user_id / roster_member_id / name columns.
     */
    public function rosterStatusFromRaw(Collection $eventMembers, ?Events $event = null): string
    {
        // Slots with no (or too few) member rows are vacancies too: clearing a
        // slot deletes its row, and the show() response synthesizes them.
        $vacancies = $event
            ? array_sum($this->slotVacancies($event, $eventMembers->pluck('slot_id')))
            : 0;

        $total    = $eventMembers->count() + $vacancies;
        $unfilled = $vacancies + $eventMembers->filter(
            fn ($m) => $m->user_id === null && $m->roster_member_id === null && empty($m->name)
        )->count();
        $subs = $eventMembers->filter(
            fn ($m) => $m->roster_member_id === null && ($m->user_id !== null || !empty($m->name))
        )->count();

        return match (true) {
            $total === 0  => 'none',
            $unfilled > 0 => 'red',
            $subs > 0     => 'yellow',
            default       => 'green',
        };
    }

    /**
     * Map an EventMember model to the array shape used in the show() response.
     */
    public function formatMember(EventMember $member): array
    {
        $isFilled = $member->user_id !== null
            || $member->roster_member_id !== null
            || !empty($member->name);

        $isSub = $isFilled && $member->roster_member_id === null;

        return [
            'id'                => $member->id,
            'user_id'           => $member->user_id,
            'roster_member_id'  => $member->roster_member_id,
            'slot_id'           => $member->slot_id,
            'band_role_id'      => $member->band_role_id,
            'name'              => $member->displayName,
            'attendance_status' => $member->attendance_status,
            'role'              => $member->roleName,
            'slot_name'         => $member->slot?->name,
            'section_name'      => $member->bandRole?->name,
            'is_filled'         => $isFilled,
            'is_sub'            => $isSub,
        ];
    }

    /**
     * Append synthetic entries for roster slots that have no EventMember row.
     */
    public function appendSyntheticSlots(Events $event, Collection $members): Collection
    {
        if (!$event->roster_id) {
            return $members;
        }

        $event->loadMissing('roster.slots.bandRole');
        $vacancies = $this->slotVacancies($event, $members->pluck('slot_id'));

        foreach ($event->roster->slots as $slot) {
            for ($i = 0; $i < ($vacancies[$slot->id] ?? 0); $i++) {
                $members->push([
                'id'                => null,
                'user_id'           => null,
                'roster_member_id'  => null,
                'slot_id'           => $slot->id,
                'band_role_id'      => $slot->band_role_id,
                'name'              => null,
                'attendance_status' => null,
                'role'              => $slot->bandRole?->name,
                'slot_name'         => $slot->name,
                'section_name'      => $slot->bandRole?->name,
                'is_filled'         => false,
                'is_sub'            => false,
                ]);
            }
        }

        return $members;
    }

    /**
     * Open positions per roster slot on [event]: each slot's quantity minus
     * the member rows already holding it. [slotIds] is the slot_id of every
     * live member row on the event. Returns [slot_id => count], positives only.
     */
    public function slotVacancies(Events $event, Collection $slotIds): array
    {
        if (!$event->roster_id) {
            return [];
        }

        $event->loadMissing('roster.slots');
        if (!$event->roster) {
            return [];
        }

        $taken = $slotIds->filter()->countBy();
        $open  = [];
        foreach ($event->roster->slots as $slot) {
            $n = max(1, (int) $slot->quantity) - ($taken[$slot->id] ?? 0);
            if ($n > 0) {
                $open[$slot->id] = $n;
            }
        }

        return $open;
    }

    /**
     * Create a new EventMember record for an unoccupied slot.
     */
    public function createSlotAssignment(\Illuminate\Http\Request $request, Events $event, $band): EventMember
    {
        $slotId = $request->input('slot_id');
        if (!$slotId) {
            abort(422, 'slot_id is required when creating a new slot assignment.');
        }

        $slot = RosterSlot::findOrFail($slotId);

        $data = [
            'event_id'          => $event->id,
            'band_id'           => $band->id,
            'slot_id'           => $slot->id,
            'band_role_id'      => $slot->band_role_id,
            'attendance_status' => 'confirmed',
        ];

        if ($request->filled('roster_member_id')) {
            $rosterMember             = \App\Models\RosterMember::findOrFail($request->input('roster_member_id'));
            $data['roster_member_id'] = $rosterMember->id;
            $data['user_id']          = $rosterMember->user_id;
            $data['name']             = $rosterMember->displayName;
            $data['email']            = $rosterMember->displayEmail;
        } elseif ($request->filled('name')) {
            $data['roster_member_id'] = null;
            $data['name']             = $request->input('name');
            $data['email']            = $request->input('email');
            $data['user_id']          = $this->resolveRegisteredSub($request->input('email'), $event->id);
        } else {
            abort(422, 'Provide roster_member_id or name for new slot assignment.');
        }

        // The (event_id, user_id) unique index still holds soft-deleted rows
        // (e.g. a member whose slot was cleared), so revive that row rather
        // than insert a duplicate.
        if (!empty($data['user_id'])) {
            $trashed = EventMember::onlyTrashed()
                ->where('event_id', $event->id)
                ->where('user_id', $data['user_id'])
                ->first();
            if ($trashed) {
                $this->reviveWith($trashed, $data);

                return $trashed;
            }
        }

        return EventMember::create($data);
    }

    /**
     * Update an existing EventMember slot assignment (assign sub, custom player, or clear).
     */
    public function updateSlotAssignment(\Illuminate\Http\Request $request, EventMember $member): void
    {
        if ($request->boolean('clear')) {
            // Remove the row, as the web roster does. Blanking it in place
            // left a nameless member that the web app rendered as "Unknown";
            // the mobile roster re-synthesizes the empty slot from slot_id.
            if (!$member->trashed()) {
                $member->delete();
            }

            return;
        }

        if (!$request->filled('roster_member_id') && !$request->filled('name')) {
            abort(422, 'Provide roster_member_id, name, or clear=true.');
        }

        if ($request->filled('roster_member_id')) {
            $rosterMember = \App\Models\RosterMember::findOrFail($request->input('roster_member_id'));
            $attrs = [
                'roster_member_id'  => $rosterMember->id,
                'user_id'           => $rosterMember->user_id,
                'name'              => $rosterMember->displayName,
                'email'             => $rosterMember->displayEmail,
                'attendance_status' => 'confirmed',
            ];
        } else {
            $attrs = [
                'roster_member_id'  => null,
                'user_id'           => $this->resolveRegisteredSub($request->input('email'), $member->event_id, $member->id),
                'name'              => $request->input('name'),
                'email'             => $request->input('email'),
                'attendance_status' => 'confirmed',
            ];
        }

        // A cleared (soft-deleted) row for the incoming user still holds the
        // (event_id, user_id) unique index; release it so this row can take it.
        if ($attrs['user_id']) {
            EventMember::onlyTrashed()
                ->where('event_id', $member->event_id)
                ->where('user_id', $attrs['user_id'])
                ->where('id', '!=', $member->id)
                ->update(['user_id' => null]);
        }

        // Fill and un-delete in one save, so a failed assignment never
        // revives the cleared player.
        $this->reviveWith($member, $attrs);
    }

    /**
     * Apply [attrs] to [member] and clear its soft delete in a single save.
     *
     * A cleared (trashed) row is a fresh assignment, not the old one coming
     * back: anything [attrs] does not set is reset, so a previous roster
     * member link, payout or notes are not carried over.
     */
    private function reviveWith(EventMember $member, array $attrs): void
    {
        if ($member->trashed()) {
            $attrs += [
                'roster_member_id' => null,
                'phone'            => null,
                'payout_amount'    => null,
                'notes'            => null,
            ];
        }

        $member->fill($attrs);
        $member->{$member->getDeletedAtColumn()} = null;
        $member->save();
    }

    /**
     * Link a custom (name/email) sub assignment to a registered account.
     * Calendar visibility for sub-only users keys on event_members.user_id
     * (UserEventsService::getSubEvents), so leaving it NULL hides the gig
     * from the sub even though they have an account.
     *
     * Returns null when there is no account with that email, or when the user
     * already holds a live row on this event. A soft-deleted row (a cleared
     * slot) is not a conflict: callers revive or release it before writing.
     */
    private function resolveRegisteredSub(?string $email, int $eventId, ?int $exceptMemberId = null): ?int
    {
        if (!$email) {
            return null;
        }

        $user = User::where('email', $email)->first();
        if (!$user) {
            return null;
        }

        $conflict = EventMember::where('event_id', $eventId)
            ->where('user_id', $user->id)
            ->when($exceptMemberId, fn ($q) => $q->where('id', '!=', $exceptMemberId))
            ->exists();
        if ($conflict) {
            return null;
        }

        // The sub-only calendar path additionally requires the global `sub`
        // role (UserEventsService pins team 0 before hasRole('sub')). Mirrors
        // the side effect SubInvitationService::inviteSubToEvent() applies for
        // registered subs; band_subs is handled by the EventMember model hook.
        $user->ensureGlobalSubRole();

        return $user->id;
    }

    /**
     * Parse the additional_data JSON blob into discrete fields.
     *
     * Returns an array with keys: timeline, is_public, attire, outside,
     * backline_provided, production_needed, lodging, performance, wedding.
     */
    public function parseAdditionalData(mixed $ad): array
    {
        $timeline = [];
        if ($ad && isset($ad->times) && is_array($ad->times)) {
            foreach ($ad->times as $t) {
                $timeline[] = [
                    'title' => $t->title ?? '',
                    'time'  => $t->time ?? null,
                    'end'   => $t->end ?? null,
                ];
            }
            usort($timeline, fn ($a, $b) => strtotime($a['time'] ?? '0') - strtotime($b['time'] ?? '0'));
        }

        $lodging = [];
        if ($ad && isset($ad->lodging) && is_array($ad->lodging)) {
            foreach ($ad->lodging as $item) {
                $lodging[] = [
                    'type'  => $item->type  ?? 'text',
                    'title' => $item->title ?? '',
                    'data'  => $item->data  ?? null,
                ];
            }
        }

        $performance = null;
        if ($ad && isset($ad->performance)) {
            $p     = $ad->performance;
            $songs = [];
            if (isset($p->songs) && is_array($p->songs)) {
                foreach ($p->songs as $song) {
                    $songs[] = ['title' => $song->title ?? null, 'url' => $song->url ?? null];
                }
            }
            $charts = [];
            if (isset($p->charts) && is_array($p->charts)) {
                foreach ($p->charts as $chart) {
                    $charts[] = ['title' => $chart->title ?? '', 'composer' => $chart->composer ?? null];
                }
            }
            $performance = [
                'notes'  => isset($p->notes) ? trim(strip_tags($p->notes)) : null,
                'songs'  => $songs,
                'charts' => $charts,
            ];
        }

        $wedding = null;
        if ($ad && isset($ad->wedding)) {
            $w      = $ad->wedding;
            $dances = [];
            if (isset($w->dances) && is_array($w->dances)) {
                foreach ($w->dances as $dance) {
                    $dances[] = ['title' => $dance->title ?? '', 'data' => $dance->data ?? null];
                }
            }
            $wedding = [
                'onsite' => isset($w->onsite) ? (bool) $w->onsite : null,
                'dances' => $dances,
                // The couple's colors (from the questionnaire); not attire.
                'colors' => isset($w->colors) && is_scalar($w->colors) ? (string) $w->colors : '',
                // Answers mapped from custom questions; the title is the question.
                'details' => collect(isset($w->details) && is_array($w->details) ? $w->details : [])
                    ->filter(fn ($detail) => trim((string) ($detail->data ?? '')) !== '')
                    ->map(fn ($detail) => ['title' => (string) ($detail->title ?? ''), 'data' => $detail->data ?? null])
                    ->values()
                    ->all(),
            ];
        }

        return [
            'timeline'          => $timeline,
            'is_public'         => isset($ad->public)            ? (bool) $ad->public            : null,
            'attire'            => ($ad && !empty($ad->attire))  ? trim(strip_tags($ad->attire))  : null,
            'outside'           => isset($ad->outside)           ? (bool) $ad->outside            : null,
            'backline_provided' => isset($ad->backline_provided) ? (bool) $ad->backline_provided  : null,
            'production_needed' => isset($ad->production_needed) ? (bool) $ad->production_needed  : null,
            'lodging'           => $lodging,
            'performance'       => $performance,
            'wedding'           => $wedding,
        ];
    }

    /**
     * Format a single event for the index list response.
     */
    public function formatForList(Events $event, Collection $members, $liveSession): array
    {
        $date = is_string($event->date) ? $event->date : $event->date->format('Y-m-d');
        $time = $event?->start_time?->format('H:i');
        $endTime = $event->end_time?->format('H:i');

        $eventSource = match ($event->eventable_type) {
            Bookings::class, 'App\\Models\\Bookings'     => 'booking',
            BandEvents::class, 'App\\Models\\BandEvents' => 'band_event',
            'App\\Models\\Rehearsal'                     => 'rehearsal',
            default                                      => 'unknown',
        };

        return [
            'id'              => $event->id,
            'key'             => $event->key,
            'title'           => $event->title,
            'date'            => $date,
            'time'            => $time,
            'end_time'        => $endTime,
            'event_type'      => $event->type?->name,
            'event_source'    => $eventSource,
            'venue_name'      => $event->resolved_venue_name,
            'venue_address'   => $event->resolved_venue_address,
            'status'          => $event->eventable?->status ?? null,
            'is_cancelled'    => $event->isCancelledRehearsal(),
            'roster_status'   => $this->rosterStatusFromRaw($members, $event),
            'live_session_id' => $liveSession?->id,
        ];
    }

    /**
     * Format a single event for the show/detail response.
     */
    public function formatForShow(Events $event, bool $canWrite, ?int $liveSessionId): array
    {
        $date = is_string($event->date) ? $event->date : $event->date->format('Y-m-d');
        $time = $event?->start_time?->format('H:i');
        $endTime = $event->end_time?->format('H:i');

        $members = $event->eventMembers
            ->whereNull('deleted_at')
            ->map(fn ($member) => $this->formatMember($member));

        $members        = $this->appendSyntheticSlots($event, $members)->values();
        $rosterStatus   = $this->rosterStatus($members);
        $additionalData = $this->parseAdditionalData($event->additional_data);

        $isBooking = in_array($event->eventable_type, [Bookings::class, 'App\\Models\\Bookings']);
        $contacts  = [];
        if ($isBooking && $event->eventable && $event->eventable->relationLoaded('contacts')) {
            $contacts = $event->eventable->contacts->map(fn ($c) => [
                'id'    => $c->id,
                'name'  => $c->name,
                'email' => $c->email,
                'phone' => $c->phone,
                'role'  => $c->pivot->role ?? null,
            ])->values()->toArray();
        }

        $attachments = $event->attachments->map(fn ($a) => $this->formatAttachment($a))->values()->toArray();

        $media = $this->mediaService->getEventMedia($event)
            ->map(fn ($m) => $this->formatMedia($m))
            ->values()
            ->toArray();

        // Structured lodging records (the `lodgings` table). NOT the same thing
        // as the singular `lodging` key spread in from $additionalData below,
        // which is the legacy freeform additional_data->lodging notes blob.
        // Both ship: the legacy key stays for backwards compatibility.
        //
        // SECURITY: this endpoint authorizes on canRead('events'), which every
        // sub of the band passes with NO assignment requirement — much looser
        // than lodging's own carve-out. Without the extra checks below, an
        // unassigned sub would receive hotel names/addresses for gigs they are
        // not on.
        //
        // Two gates, because neither alone is sufficient:
        //  1. canRead('lodging') — keeps out subs with no current assignment
        //     anywhere in the band, and any role without read:lodging.
        //  2. per-event assignment — canRead('lodging') is band-wide
        //     (hasCurrentSubAssignmentForBand), so a sub assigned to gig A
        //     would otherwise still see gig B's stays. Non-members must be
        //     assigned to THIS event.
        $lodgings = [];
        $viewer   = Auth::user();
        $bandId   = $event->eventable?->band_id;
        if ($viewer && $bandId && $viewer->canRead('lodging', $bandId)) {
            $isMember = $viewer->bands()->contains('id', $bandId);
            $maySee   = $isMember || in_array(
                (int) $event->id,
                app(UserEventsService::class)->getEventIds(Carbon::now()->subYear()),
                true,
            );

            if ($maySee) {
                $lodgings = $event->lodgings()
                    ->withCount(['rooms', 'attachments'])
                    ->orderBy('check_in_at')
                    ->get()
                    ->map(fn ($l) => $this->lodgingService->formatSummary($l))
                    ->values()
                    ->toArray();
            }
        }

        return [
            'id'              => $event->id,
            'key'             => $event->key,
            'title'           => $event->title,
            'date'            => $date,
            'time'            => $time,
            'end_time'        => $endTime,
            'notes'           => $event->notes,
            'event_type'      => $event->type?->name,
            'event_type_id'   => $event->event_type_id,
            'venue_name'      => $event->resolved_venue_name,
            'venue_address'   => $event->resolved_venue_address,
            'status'          => $event->eventable?->status ?? null,
            'eventable_type'  => class_basename($event->eventable_type),
            'eventable_id'    => $event->eventable_id,
            'can_write'       => $canWrite,
            'live_session_id' => $liveSessionId,
            'roster_status'   => $rosterStatus,
            'members'         => $members,
            'contacts'        => $contacts,
            'attachments'     => $attachments,
            'media'           => $media,
            'lodgings'        => $lodgings,
            ...$additionalData,
        ];
    }

    /**
     * Format an attachment model to its API shape.
     */
    public function formatAttachment(EventAttachment $attachment): array
    {
        return [
            'id'        => $attachment->id,
            'filename'  => $attachment->filename,
            'mime_type' => $attachment->mime_type,
            'file_size' => $attachment->file_size,
            'url'       => $attachment->url,
        ];
    }

    /**
     * Format a media-library file to its API shape.
     */
    public function formatMedia(MediaFile $m): array
    {
        return [
            'id'             => $m->id,
            'filename'       => $m->filename,
            'title'          => $m->title,
            'description'    => $m->description,
            'media_type'     => $m->media_type,
            'mime_type'      => $m->mime_type,
            'file_size'      => $m->file_size,
            'formatted_size' => $m->formatted_size,
            'folder_path'    => $m->folder_path,
            'thumbnail_url'  => $m->thumbnail_url,
            'created_at'     => $m->created_at?->toIso8601String(),
        ];
    }

    /**
     * Apply incoming request fields to the event's additional_data blob.
     */
    public function applyAdditionalDataChanges(\stdClass $ad, Request $request): \stdClass
    {
        foreach (['attire', 'outside', 'backline_provided', 'production_needed'] as $field) {
            if ($request->has($field)) {
                $ad->$field = is_bool($request->input($field))
                    ? $request->boolean($field)
                    : $request->input($field);
            }
        }

        if ($request->has('is_public')) {
            $ad->public = $request->boolean('is_public');
        }

        if ($request->has('timeline')) {
            $ad->times = $this->timelineFromRequest($request->input('timeline', []), $ad->times ?? []);
        }

        if ($request->has('lodging')) {
            $ad->lodging = array_map(
                fn ($row) => [
                    'title' => $row['title'],
                    'type'  => $row['type'],
                    // For the "Provided" checkbox row, coerce data to bool
                    // so the read side's `data == true` comparison works.
                    'data'  => ($row['type'] ?? null) === 'checkbox'
                        ? (bool) ($row['data'] ?? false)
                        : ($row['data'] ?? null),
                ],
                $request->input('lodging', [])
            );
        }

        if ($request->has('wedding')) {
            if (!isset($ad->wedding) || !is_object($ad->wedding)) {
                $ad->wedding = new \stdClass();
            }
            $w = $request->input('wedding');
            if (array_key_exists('onsite', $w)) {
                $ad->wedding->onsite = isset($w['onsite']) ? (bool) $w['onsite'] : null;
            }
            if (array_key_exists('colors', $w)) {
                $ad->wedding->colors = (string) ($w['colors'] ?? '');
            }
            if (array_key_exists('dances', $w)) {
                $ad->wedding->dances = array_map(
                    fn ($dance) => ['title' => $dance['title'], 'data' => $dance['data'] ?? null],
                    $w['dances']
                );
            }
            if (array_key_exists('details', $w)) {
                $ad->wedding->details = array_map(
                    fn ($detail) => ['title' => $detail['title'], 'data' => $detail['data'] ?? null],
                    $w['details']
                );
            }
        }

        return $ad;
    }

    /**
     * The timeline entries to store from a request's `timeline`. An entry
     * keeps its `end` only when it has one; with no `end` key at all (apps
     * from before item end times) it keeps the end already stored for the
     * same title and time (compared as 'Y-m-d H:i', since the app rewrites
     * "2026-12-20T15:00" as "2026-12-20 15:00"), so editing on an older app
     * doesn't wipe them.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @param  iterable<mixed>  $stored
     * @return list<array{title: string, time: string|null, end?: string}>
     */
    private function timelineFromRequest(array $entries, iterable $stored): array
    {
        $storedEnds = [];
        foreach ($stored as $old) {
            $old = (array) $old;
            if (! empty($old['end'])) {
                $storedEnds[$this->timelineKey($old['title'] ?? '', $old['time'] ?? null)] = $old['end'];
            }
        }

        $times = [];
        foreach ($entries as $entry) {
            $row = ['title' => $entry['title'], 'time' => $entry['time'] ?? null];
            $end = array_key_exists('end', $entry)
                ? $entry['end']
                : ($storedEnds[$this->timelineKey($row['title'], $row['time'])] ?? null);
            if ($end !== null && $end !== '') {
                $row['end'] = $end;
            }
            $times[] = $row;
        }

        return $times;
    }

    /** An entry's title and time as a lookup key, the time without seconds or a 'T'. */
    private function timelineKey(mixed $title, mixed $time): string
    {
        $time = is_string($time) ? $time : '';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $time, $m)) {
            $time = "{$m[1]} {$m[2]}";
        }

        return (is_string($title) ? $title : '') . '|' . $time;
    }
}
