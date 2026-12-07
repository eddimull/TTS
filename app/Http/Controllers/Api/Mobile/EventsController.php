<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mobile\AssignSubRequest;
use App\Http\Requests\Mobile\EventIndexRequest;
use App\Http\Requests\Mobile\EventSubsRequest;
use App\Http\Requests\Mobile\UpdateEventRequest;
use App\Http\Requests\Mobile\UploadEventAttachmentRequest;
use App\Models\BandEvents;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\EventAttachment;
use App\Models\Events;
use App\Models\EventMember;
use App\Models\LiveSetlistSession;
use App\Models\SubstituteCallList;
use App\Services\Mobile\EventDataService;
use App\Services\UserEventsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventsController extends Controller
{
    public function __construct(private readonly EventDataService $eventData) {}

    /**
     * GET /api/mobile/bands/{band}/events
     */
    public function index(EventIndexRequest $request, Bands $band): JsonResponse
    {
        if (!$request->user()->canRead('events', $band->id)) {
            abort(403);
        }

        // Resolve the exact set of events this user is entitled to see using the
        // same logic the web dashboard uses (UserEventsService). For a sub-only
        // user this is just their assigned events, not every band event — which
        // is what keeps the mobile list identical to the web list. The service
        // owns the date window (default: now()->subHours(72)); the {band} route
        // then narrows that user-scoped set to this band.
        $afterDate  = $request->filled('from') ? Carbon::parse($request->input('from')) : null;
        $beforeDate = $request->filled('to') ? Carbon::parse($request->input('to'))->addDay() : null;

        $entitledIds = (new UserEventsService())->getEventIds($afterDate, $beforeDate);

        if (empty($entitledIds)) {
            return response()->json(['events' => []]);
        }

        $events = Events::whereIn('id', $entitledIds)
            ->where(function ($q) use ($band) {
                $q->where(function ($inner) use ($band) {
                    $inner->where('eventable_type', Bookings::class)
                        ->whereHas('eventable', fn ($bq) => $bq->where('band_id', $band->id));
                })->orWhere(function ($inner) use ($band) {
                    $inner->where('eventable_type', BandEvents::class)
                        ->whereHas('eventable', fn ($bq) => $bq->where('band_id', $band->id));
                })->orWhere(function ($inner) use ($band) {
                    $inner->where('eventable_type', 'App\\Models\\Rehearsal')
                        ->whereHas('eventable', fn ($rq) => $rq->where('band_id', $band->id));
                });
            })
            ->with(['eventable', 'type', 'roster.slots'])
            ->orderBy('date')->orderBy('start_time')
            ->get();

        $eventIds = $events->pluck('id')->all();

        $liveSessions   = collect();
        $membersByEvent = collect();

        if (!empty($eventIds)) {
            $liveSessions = LiveSetlistSession::whereIn('event_id', $eventIds)
                ->whereIn('status', ['active', 'paused'])
                ->get()->keyBy('event_id');

            $membersByEvent = EventMember::whereIn('event_id', $eventIds)
                ->whereNull('deleted_at')
                ->get(['event_id', 'user_id', 'roster_member_id', 'name', 'slot_id'])
                ->groupBy('event_id');
        }

        $mapped = $events->map(fn ($event) => $this->eventData->formatForList(
            $event,
            $membersByEvent->get($event->id, collect()),
            $liveSessions->get($event->id),
        ));

        return response()->json(['events' => $mapped->values()]);
    }

    /**
     * GET /api/mobile/events/{event}
     */
    public function show(Request $request, Events $event): JsonResponse
    {
        // Load only what the access gates need — NOT the full payload — so an
        // unauthorized viewer's request is rejected before we do the work of
        // hydrating contacts/attachments/members for formatForShow().
        $event->loadMissing('eventable.band');

        $band = $event->eventable?->band ?? abort(404, 'Band not found for this event.');

        if (!$request->user()->canRead('events', $band->id)) {
            abort(403);
        }

        // canRead('events') is band-WIDE for a sub (User::canRead grants it to
        // any sub of the band with no per-gig check), and resolveRouteBinding()
        // also accepts numeric ids — so without this second gate a sub's token
        // could enumerate every gig in their band and read contacts,
        // attachments and notes for gigs they were never called for.
        //
        // bands() is owners+members and excludes subs, so full members are
        // unaffected. UserEventsService resolves Auth::user() internally and
        // self-manages the Spatie permissions team; the one-year lookback
        // overrides its default 72-hour window so a sub can still open a gig
        // they played recently. 404 (not 403) hides existence, matching the
        // LodgingsController::show() precedent.
        if (!$request->user()->bands()->contains('id', $band->id)) {
            $assignedEventIds = app(UserEventsService::class)
                ->getEventIds(Carbon::now()->subYear());

            if (!in_array((int) $event->id, $assignedEventIds, true)) {
                abort(404);
            }
        }

        // Viewer is authorized — now load the rest of the payload.
        $event->load([
            'eventable.contacts',
            'type', 'eventMembers.user', 'eventMembers.rosterMember',
            'eventMembers.bandRole', 'eventMembers.slot', 'attachments',
        ]);
        // load() replaces the `eventable` relation object, so re-grab $band
        // rather than dereference the pre-gate copy above.
        $band = $event->eventable->band;

        $liveSessionId = LiveSetlistSession::where('event_id', $event->id)
            ->whereIn('status', ['active', 'paused'])
            ->value('id');

        return response()->json([
            'event' => $this->eventData->formatForShow(
                $event,
                $request->user()->canWrite('events', $band->id),
                $liveSessionId,
            ),
        ]);
    }

    /**
     * GET /api/mobile/events/{event}/subs?band_role_id={id}
     */
    public function subs(EventSubsRequest $request, Events $event): JsonResponse
    {
        $event->loadMissing('eventable.band');
        $band = $event->eventable?->band ?? abort(404, 'Band not found.');

        // The substitute call list (names + emails) feeds the sub-assignment
        // picker in the mobile app, which is only reachable when the viewer
        // has event write access (see EventDetailScreen's `canWrite`-gated
        // onAssignSub). canRead('events') would let ANY sub of the band read
        // every other sub's contact info band-wide — canWrite matches the
        // sibling assignSub() gate below and has no sub carve-out.
        if (!$request->user()->canWrite('events', $band->id)) {
            abort(403);
        }

        $subs = SubstituteCallList::where('band_id', $band->id)
            ->where('band_role_id', (int) $request->input('band_role_id'))
            ->with(['rosterMember.user', 'bandRole'])
            ->orderBy('priority')
            ->get()
            ->map(fn ($s) => [
                'id'               => $s->id,
                'name'             => $s->displayName,
                'email'            => $s->displayEmail,
                'band_role_id'     => $s->band_role_id,
                'role_name'        => $s->bandRole?->name,
                'roster_member_id' => $s->roster_member_id,
                'is_custom'        => $s->isCustomPlayer(),
                'priority'         => $s->priority,
            ]);

        return response()->json(['subs' => $subs->values()]);
    }

    /**
     * POST /api/mobile/events/{event}/members/{memberId}/sub
     */
    public function assignSub(AssignSubRequest $request, Events $event, int $memberId): JsonResponse
    {
        $event->loadMissing('eventable.band');
        $band = $event->eventable?->band ?? abort(404, 'Band not found.');

        if (!$request->user()->canWrite('events', $band->id)) {
            abort(403);
        }

        $member = DB::transaction(function () use ($request, $event, $band, $memberId) {
            if ($memberId === 0) {
                return $this->eventData->createSlotAssignment($request, $event, $band);
            }

            // withTrashed: clearing a slot soft-deletes its row, and a client
            // holding the pre-clear id may assign straight back into it.
            $member = EventMember::withTrashed()->where('event_id', $event->id)->findOrFail($memberId);
            $this->eventData->updateSlotAssignment($request, $member);

            return $member;
        });

        return response()->json(['message' => 'Sub assigned.', 'member_id' => $member->id]);
    }

    /**
     * PATCH /api/mobile/events/{event}
     */
    public function update(UpdateEventRequest $request, Events $event): JsonResponse
    {
        $event->loadMissing('eventable.band');
        $band = $event->eventable?->band ?? abort(404, 'Band not found for this event.');

        if (!$request->user()->canWrite('events', $band->id)) {
            abort(403);
        }

        $ad = $this->eventData->applyAdditionalDataChanges(
            $event->additional_data ?? new \stdClass(),
            $request,
        );

        $event->update([
            ...$request->only(['title', 'date', 'start_time', 'end_time', 'notes', 'venue_name', 'venue_address', 'price']),
            'additional_data' => $ad,
        ]);

        // Mirror venue writes (including null-clears) onto eventables that
        // still carry their own venue columns (e.g. rehearsals). Otherwise
        // rehearsal screens keep showing the old venue, and resolved_venue_*
        // resurrects it whenever the event row is null.
        $venueData = $request->only(['venue_name', 'venue_address']);
        $eventable = $event->eventable;
        if ($venueData && $eventable) {
            $mirror = array_filter($venueData, fn ($k) => $eventable->isFillable($k), ARRAY_FILTER_USE_KEY);
            if ($mirror) {
                $eventable->update($mirror);
            }
        }

        return response()->json(['message' => 'Event updated successfully.']);
    }

    /**
     * POST /api/mobile/events/{event}/attachments
     */
    public function uploadAttachment(UploadEventAttachmentRequest $request, Events $event): JsonResponse
    {
        $event->loadMissing('eventable.band');
        $band = $event->eventable?->band ?? abort(404, 'Band not found for this event.');

        if (!$request->user()->canWrite('events', $band->id)) {
            abort(403);
        }

        $file      = $request->file('file');
        $disk      = config('filesystems.default');
        $extension = $file->getClientOriginalExtension();
        $filename  = Str::uuid() . ($extension ? '.' . $extension : '');
        $path      = $file->storeAs($band->site_name . '/event_uploads', $filename, $disk);

        $attachment = EventAttachment::create([
            'event_id'        => $event->id,
            'filename'        => $file->getClientOriginalName(),
            'stored_filename' => $path,
            'mime_type'       => $file->getMimeType(),
            'file_size'       => $file->getSize(),
            'disk'            => $disk,
        ]);

        return response()->json(['attachment' => $this->eventData->formatAttachment($attachment)], 201);
    }

    /**
     * DELETE /api/mobile/events/{event}/attachments/{attachment}
     */
    public function deleteAttachment(Request $request, Events $event, EventAttachment $attachment): JsonResponse
    {
        $event->loadMissing('eventable.band');
        $band = $event->eventable?->band ?? abort(404, 'Band not found for this event.');

        if (!$request->user()->canWrite('events', $band->id)) {
            abort(403);
        }

        abort_if($attachment->event_id !== $event->id, 404);
        $attachment->delete();

        return response()->json(['message' => 'Attachment deleted.']);
    }
}
