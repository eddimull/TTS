<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\PandaDocVoidException;
use App\Http\Controllers\Controller;
use App\Http\Requests\DownloadBookingContractRequest;
use App\Http\Requests\Mobile\BookingIndexRequest;
use App\Http\Requests\Mobile\SendBookingContractRequest;
use App\Http\Requests\Mobile\StoreBookingContactRequest;
use App\Http\Requests\Mobile\StoreBookingPaymentRequest;
use App\Http\Requests\Mobile\StoreBookingRequest;
use App\Http\Requests\Mobile\UpdateBookingContactRequest;
use App\Http\Requests\Mobile\UpdateBookingContractTermsRequest;
use App\Http\Requests\Mobile\UpdateBookingRequest;
use App\Http\Requests\Mobile\UploadBookingContractRequest;
use App\Http\Requests\Mobile\WriteOffBookingBalanceRequest;
use App\Models\Bands;
use App\Models\BookingContacts;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\Contracts;
use App\Models\EventMember;
use App\Models\Events;
use App\Models\Payments;
use App\Notifications\BalanceSettled;
use App\Services\BookingActivityService;
use App\Services\BookingContactService;
use App\Services\ContractAmendmentService;
use App\Services\Mobile\BookingFormatter;
use App\Services\Mobile\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingsController extends Controller
{
    public function __construct(
        private readonly BookingFormatter $formatter,
        private readonly BookingService $bookingService,
        private readonly BookingContactService $contacts,
    ) {}

    /**
     * GET /api/mobile/bands/{band}/bookings
     */
    public function index(BookingIndexRequest $request, Bands $band): JsonResponse
    {
        $query = $band->bookings()
            ->with(['contacts', 'band', 'events', 'writeOffUser:id,name'])
            ->withSum(['payments as payment_total_cents' => fn ($q) => $q->where('status', 'paid')], 'amount');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->boolean('upcoming')) {
            $query->whereHas('events', fn ($q) => $q->whereDate('date', '>=', now()->toDateString()));
        }

        if ($request->filled('year')) {
            $query->whereHas('events', fn ($q) => $q->whereYear('date', $request->integer('year')));
        }

        $bookings = $query->get()
            ->sortByDesc(fn ($b) => $b->start_date?->format('Y-m-d') ?? '')
            ->values();

        return response()->json([
            'bookings' => $bookings->map(fn ($b) => $this->formatter->format($b))->values(),
        ]);
    }

    /**
     * GET /api/mobile/me/bookings
     *
     * Returns bookings across every band the authenticated user belongs to.
     * Used by the multi-band Bookings tab on mobile.
     */
    public function indexForUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to'   => 'nullable|date_format:Y-m-d',
        ]);
        if (
            !empty($validated['from']) &&
            !empty($validated['to']) &&
            $validated['from'] > $validated['to']
        ) {
            throw ValidationException::withMessages([
                'from' => ['from must be on or before to'],
            ]);
        }

        $user = $request->user();
        // Use bands() not allBands(): subs are authorized at the event level
        // (see User::getEventsAttribute) and bookings carry money/contract info
        // they shouldn't see. Subs get an empty Bookings tab; their assigned
        // events still surface via the Dashboard/events endpoints.
        $bandIds = $user->bands()->pluck('id');

        $query = Bookings::query()
            ->with(['band', 'contacts', 'events', 'writeOffUser:id,name'])
            // Aggregate paid payments into payment_total_cents (raw cents) so the
            // amount_paid accessor uses its fast-path instead of one sum() query
            // per booking (N+1), without serializing the full payments relation
            // into the list response.
            ->withSum(['payments as payment_total_cents' => fn ($q) => $q->where('status', 'paid')], 'amount')
            ->whereIn('band_id', $bandIds);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->boolean('upcoming')) {
            $query->whereHas('events', fn ($q) => $q->whereDate('date', '>=', now()->toDateString()));
        }

        if ($request->filled('year')) {
            $query->whereHas('events', fn ($q) => $q->whereYear('date', $request->integer('year')));
        }

        if (!empty($validated['from'])) {
            $query->whereHas('events', fn ($q) => $q->whereDate('date', '>=', $validated['from']));
        }

        if (!empty($validated['to'])) {
            $query->whereHas('events', fn ($q) => $q->whereDate('date', '<=', $validated['to']));
        }

        $bookings = $query->get()
            ->sortByDesc(fn ($b) => $b->start_date?->format('Y-m-d') ?? '')
            ->values();

        return response()->json([
            'bookings' => $bookings->map(fn ($b) => $this->formatter->format($b))->values(),
        ]);
    }

    /**
     * GET /api/mobile/bands/{band}/bookings/{booking}
     */
    public function show(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        $booking->load(['contacts', 'events', 'contract', 'payments', 'band', 'lodgings' => function ($q) {
            $q->withCount(['rooms', 'attachments'])->orderBy('check_in_at');
        }]);

        return response()->json(['booking' => $this->formatter->format($booking)]);
    }

    public function store(StoreBookingRequest $request, Bands $band): JsonResponse
    {
        $validated = $request->validated();

        $status = ($validated['contract_option'] ?? 'default') === 'none' ? 'confirmed' : 'draft';

        // date/start_time/end_time/venue_name/venue_address live on events,
        // not bookings. Store only booking-level fields here; each entry in
        // the `events` array becomes its own Event row.
        $booking = $this->bookingService->createBooking($band, [
            'name'            => $validated['name'],
            'event_type_id'   => $validated['event_type_id'],
            'price'           => $validated['price'] ?? null,
            'contract_option' => $validated['contract_option'] ?? 'default',
            'notes'           => $validated['notes'] ?? null,
            'status'          => $status,
        ], $validated['events'], Auth::id());

        return response()->json([
            'booking' => $this->formatter->format(
                $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
            ),
        ], 201);
    }

    public function update(UpdateBookingRequest $request, Bands $band, Bookings $booking): JsonResponse
    {
        $validated = $request->validated();
        $oldPrice  = (float) $booking->price;

        $booking->update($validated);

        if (isset($validated['price']) && (float) $validated['price'] !== $oldPrice) {
            $this->bookingService->redistributeEventValues($booking->fresh());
        }

        return response()->json([
            'booking' => $this->formatter->format(
                $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
            ),
        ]);
    }

    public function destroy(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        $booking->contacts()->detach();
        $booking->delete();

        return response()->json(['message' => 'Booking deleted']);
    }

    public function cancel(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        $booking->update(['status' => 'cancelled']);

        return response()->json([
            'booking' => $this->formatter->format(
                $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
            ),
        ]);
    }

    public function storeEvent(
        \App\Http\Requests\Mobile\StoreBookingEventRequest $request,
        Bands $band,
        Bookings $booking,
    ): JsonResponse {
        $event = $booking->events()->create(array_merge(
            $request->validated(),
            ['key' => Str::uuid()],
        ));

        // Redistribute event values when a new event is added.
        $this->bookingService->redistributeEventValues($booking->fresh());

        return response()->json([
            'event' => $this->formatter->formatEvent($event->fresh()),
        ], 201);
    }

    public function updateEvent(
        \App\Http\Requests\Mobile\UpdateBookingEventRequest $request,
        Bands $band,
        Bookings $booking,
        Events $event,
    ): JsonResponse {
        if ($event->eventable_type !== Bookings::class || $event->eventable_id !== $booking->id) {
            return response()->json(['error' => 'Event does not belong to this booking.'], 404);
        }

        $event->update($request->validated());

        return response()->json([
            'event' => $this->formatter->formatEvent($event->fresh()),
        ]);
    }

    public function destroyEvent(
        Bands $band,
        Bookings $booking,
        Events $event,
    ): JsonResponse {
        if ($event->eventable_type !== Bookings::class || $event->eventable_id !== $booking->id) {
            return response()->json(['error' => 'Event does not belong to this booking.'], 404);
        }

        if ($booking->events()->count() <= 1) {
            return response()->json([
                'error' => 'Cannot delete the last event of a booking. A booking must have at least one event.',
            ], 422);
        }

        $event->delete();
        $this->bookingService->redistributeEventValues($booking->fresh());

        return response()->json(['message' => 'Event deleted.']);
    }

    public function contactLibrary(Request $request, Bands $band): JsonResponse
    {
        $q = $request->query('q', '');

        $contacts = Contacts::where('band_id', $band->id)
            ->when($q, fn ($query) => $query->where(function ($q2) use ($q) {
                $q2->where('name', 'like', "%{$q}%")
                   ->orWhere('email', 'like', "%{$q}%");
            }))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'email', 'phone']);

        return response()->json(['contacts' => $contacts]);
    }

    public function storeContact(StoreBookingContactRequest $request, Bands $band, Bookings $booking): JsonResponse
    {
        $validated = $request->validated();

        $this->contacts->attach($band, $booking, $validated);

        return response()->json([
            'contacts' => $this->formatter->formatContacts($booking->fresh()->contacts),
        ]);
    }

    public function updateContact(UpdateBookingContactRequest $request, Bands $band, Bookings $booking, BookingContacts $bookingContact): JsonResponse
    {
        $bookingContact->update($request->validated());

        return response()->json([
            'contacts' => $this->formatter->formatContacts($booking->fresh()->contacts),
        ]);
    }

    public function destroyContact(Request $request, Bands $band, Bookings $booking, BookingContacts $bookingContact): JsonResponse
    {
        $bookingContact->delete();

        return response()->json(['message' => 'Contact removed']);
    }

    public function storePayment(StoreBookingPaymentRequest $request, Bands $band, Bookings $booking): JsonResponse
    {
        $validated = $request->validated();

        $payment = $booking->payments()->create([
            'name'         => $validated['name'],
            'amount'       => $validated['amount'],
            'date'         => $validated['date'],
            'payment_type' => $validated['payment_type'],
            'status'       => $validated['status'] ?? 'paid',
            'band_id'      => $band->id,
            'user_id'      => Auth::id(),
            'payer_type'   => \App\Models\User::class,
            'payer_id'     => Auth::id(),
        ]);

        $booking->refresh();

        return response()->json([
            'payment'     => $this->formatter->formatPayment($payment),
            'amount_paid' => (string) $booking->amount_paid,
            'amount_due'  => (string) $booking->amount_due,
            'is_paid'     => (bool) $booking->is_paid,
        ]);
    }

    public function destroyPayment(Request $request, Bands $band, Bookings $booking, Payments $payment): JsonResponse
    {
        $payment->delete();
        $booking->refresh();

        return response()->json([
            'message'     => 'Payment deleted',
            'amount_paid' => (string) $booking->amount_paid,
            'amount_due'  => (string) $booking->amount_due,
            'is_paid'     => (bool) $booking->is_paid,
        ]);
    }

    /**
     * POST /api/mobile/bands/{band}/bookings/{booking}/write-off
     *
     * Settles the booking's remaining balance without recording a payment:
     * amount_due drops to 0 and is_paid turns true, while amount_paid (real
     * money) is unchanged. The client is only told when notify_client is true,
     * and then only that the balance is settled.
     */
    public function writeOff(WriteOffBookingBalanceRequest $request, Bands $band, Bookings $booking): JsonResponse
    {
        $notify = $request->boolean('notify_client');
        $note = $request->validated('note');
        $user = $request->user();

        $error = DB::transaction(function () use ($booking, $note, $user) {
            $locked = Bookings::whereKey($booking->id)->lockForUpdate()->first();

            if ($locked->isWrittenOff()) {
                return ['amount_due', 'This booking\'s balance has already been written off.'];
            }

            $dueCents = max(0, $locked->priceCents() - $locked->settledCents());
            if ($dueCents <= 0) {
                return ['amount_due', 'Nothing is owed on this booking.'];
            }

            // forceFill: the write-off columns are deliberately not mass-assignable.
            // The save fires BroadcastsBandChanges so band clients refresh.
            $locked->forceFill([
                'written_off_amount' => $dueCents,
                'written_off_at'     => now(),
                'written_off_by'     => $user->id,
                'write_off_note'     => $note,
            ])->save();

            return null;
        });

        if ($error) {
            [$field, $message] = $error;

            return response()->json([
                'message' => $message,
                'error'   => $message,
                'errors'  => [$field => [$message]],
            ], 422);
        }

        $booking->refresh();

        if ($notify) {
            $booking->contacts
                ->filter(fn ($contact) => filled($contact->email))
                ->each(fn ($contact) => $contact->notify(new BalanceSettled($booking)));
        }

        activity()
            ->performedOn($booking)
            ->causedBy($user)
            ->withProperties([
                'amount'          => number_format($booking->writtenOffCents() / 100, 2, '.', ''),
                'client_notified' => $notify,
                'note'            => $note,
            ])
            ->log('balance_written_off');

        return response()->json($this->paymentStateResponse($booking));
    }

    /**
     * DELETE /api/mobile/bands/{band}/bookings/{booking}/write-off
     *
     * Undoes a write-off so the balance is owed again. Never notifies the client.
     */
    public function undoWriteOff(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        $user = $request->user();

        $amountCents = DB::transaction(function () use ($booking) {
            $locked = Bookings::whereKey($booking->id)->lockForUpdate()->first();

            if (!$locked->isWrittenOff()) {
                return null;
            }

            $amountCents = $locked->writtenOffCents();
            $locked->forceFill([
                'written_off_amount' => 0,
                'written_off_at'     => null,
                'written_off_by'     => null,
                'write_off_note'     => null,
            ])->save();

            return $amountCents;
        });

        if ($amountCents === null) {
            $error = 'This booking has no write-off to undo.';

            return response()->json([
                'message' => $error,
                'error'   => $error,
                'errors'  => ['write_off' => [$error]],
            ], 422);
        }

        $booking->refresh();

        activity()
            ->performedOn($booking)
            ->causedBy($user)
            ->withProperties([
                'amount'          => number_format($amountCents / 100, 2, '.', ''),
                'client_notified' => false,
            ])
            ->log('balance_write_off_undone');

        return response()->json($this->paymentStateResponse($booking));
    }

    /**
     * Same money fields storePayment returns, plus the write-off.
     */
    private function paymentStateResponse(Bookings $booking): array
    {
        return [
            'amount_paid' => (string) $booking->amount_paid,
            'amount_due'  => (string) $booking->amount_due,
            'is_paid'     => (bool) $booking->is_paid,
            'write_off'   => $booking->writeOffSummary(),
        ];
    }

    public function showContract(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        $booking->loadMissing('contract');
        $c = $booking->contract;

        return response()->json([
            'contract_option' => $booking->contract_option,
            'contract'        => $c ? [
                'id'           => $c->id,
                'status'       => $c->status,
                'asset_url'    => $c->asset_url,
                'envelope_id'  => $c->envelope_id,
                'custom_terms' => $c->custom_terms,
                'updated_at'   => $c->updated_at?->toIso8601String(),
            ] : null,
        ]);
    }

    public function viewContract(Bands $band, Bookings $booking)
    {
        $contract = $booking->contract;
        if (!$contract || !$contract->asset_url) {
            abort(404, 'Contract not found');
        }

        $filePath = $contract->getFilePath();
        if (!Storage::disk('s3')->exists($filePath)) {
            abort(404, 'Contract file not found');
        }

        $stream = Storage::disk('s3')->readStream($filePath);

        return response()->stream(
            function () use ($stream) { fpassthru($stream); },
            200,
            [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . basename($filePath) . '"',
            ]
        );
    }

    public function downloadContract(DownloadBookingContractRequest $request, Bands $band, Bookings $booking)
    {
        $contract  = $booking->contract;
        $generated = ($booking->contract_option ?? 'default') === 'default';

        // A stored PDF is what was sent (or signed, or uploaded); always serve
        // it once the contract has left draft. An editable draft is rendered
        // fresh instead, with the chosen signers: any PDF stored for it (from
        // an amend or a failed send) no longer matches the terms.
        $editableDraft = $generated
            && $booking->status === 'draft'
            && $contract?->status !== 'completed';

        if (!$editableDraft && $contract && $contract->asset_url) {
            $filePath = $contract->getFilePath();
            if (!Storage::disk('s3')->exists($filePath)) {
                abort(404, 'Contract file not found');
            }

            $stream = Storage::disk('s3')->readStream($filePath);

            return response()->stream(
                function () use ($stream) { fpassthru($stream); },
                200,
                [
                    'Content-Type'        => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="' . basename($filePath) . '"',
                ]
            );
        }

        if (!$generated) {
            abort(404, 'Contract not found');
        }

        try {
            $pdf = $booking->getContractPdf($request->signerContacts());
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'error'   => 'Band address incomplete',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'error'   => 'Contract generation failed',
                'message' => $e->getMessage(),
            ], 500);
        }

        $filename = Str::slug($booking->name . '_Contract', '_') . '.pdf';

        return response()->streamDownload(
            function () use ($pdf) { echo $pdf; },
            $filename,
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function viewContractUrl(Bands $band, Bookings $booking): JsonResponse
    {
        if (!$booking->contract || !$booking->contract->asset_url) {
            abort(404, 'Contract not found');
        }

        $expiresAt = now()->addMinutes(15);
        $url = URL::temporarySignedRoute(
            'mobile.bookings.contract.view.signed',
            $expiresAt,
            ['band' => $band->id, 'booking' => $booking->id],
        );

        return response()->json([
            'url'        => $url,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    public function viewContractSigned(Bands $band, Bookings $booking)
    {
        if (!request()->hasValidSignature()) {
            abort(403);
        }

        return $this->viewContract($band, $booking);
    }

    public function uploadContract(UploadBookingContractRequest $request, Bands $band, Bookings $booking): JsonResponse
    {
        $path     = Storage::put("contracts/bookings/{$booking->id}", $request->file('pdf'));
        $contract = $booking->contract;

        if (!$contract) {
            $contract = $booking->contract()->create([
                'author_id' => Auth::id(),
                'status'    => 'completed',
            ]);
        }

        $contract->update(['asset_url' => $path, 'status' => 'completed']);
        $booking->update(['contract_option' => 'external', 'status' => 'confirmed']);

        return response()->json([
            'booking' => $this->formatter->format(
                $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
            ),
        ]);
    }

    public function sendContract(SendBookingContractRequest $request, Bands $band, Bookings $booking): JsonResponse
    {
        $booking->loadMissing(['contacts', 'contract']);
        $signers    = $request->signerContacts();
        $ccContacts = $request->ccContacts();

        if ($signers->isEmpty()) {
            return response()->json(['message' => 'Signer contact not found on this booking.'], 422);
        }

        try {
            $contractPdf = $booking->getContractPdf($signers);
            $booking->storeContractPdf($contractPdf);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Contract generation failed: ' . $e->getMessage()], 500);
        }

        $booking->refresh();
        $contract = $booking->contract;

        if (!$contract) {
            return response()->json(['message' => 'No contract record found after generation.'], 500);
        }

        try {
            $contract->sendToPandaDoc($signers, $ccContacts);
            $booking->update(['status' => 'pending']);

            return response()->json([
                'booking' => $this->formatter->format(
                    $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
                ),
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to send contract: ' . $e->getMessage()], 500);
        }
    }

    public function amendContract(
        Request $request,
        Bands $band,
        Bookings $booking,
        ContractAmendmentService $amendmentService
    ): JsonResponse {
        try {
            $amendmentService->amend($booking);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (PandaDocVoidException $e) {
            report($e);
            return response()->json([
                'message' => 'PandaDoc wouldn\'t recall this contract. Please try again, or void it from the PandaDoc dashboard.',
            ], 502);
        } catch (\Exception $e) {
            report($e);
            return response()->json(['message' => 'Failed to amend contract. Please try again.'], 500);
        }

        return response()->json([
            'booking' => $this->formatter->format(
                $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
            ),
        ]);
    }

    public function saveContractTerms(
        UpdateBookingContractTermsRequest $request,
        Bands $band,
        Bookings $booking
    ): JsonResponse {
        $validated = $request->validated();

        $contract = $booking->contract()->firstOrCreate(
            [],
            ['author_id' => $request->user()->id]
        );

        $contract->update([
            'custom_terms'        => $validated['custom_terms'],
            'buyer_name_override' => $validated['buyer_name_override'] ?? null,
            // Older app versions don't send this: leave it as it is.
            ...(array_key_exists('balance_due_days', $validated)
                ? ['balance_due_days' => $validated['balance_due_days']]
                : []),
        ]);

        return response()->json([
            'booking' => $this->formatter->format(
                $booking->fresh()->load(['contacts', 'events', 'contract', 'payments', 'band'])
            ),
        ]);
    }

    public function showHistory(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        try {
            $history = (new BookingActivityService())->getBookingTimeline($booking);
            return response()->json(['history' => $history]);
        } catch (\Exception) {
            return response()->json(['history' => []]);
        }
    }

    public function contractHistory(Request $request, Contracts $contract): JsonResponse
    {
        // Resolve the owning band via the polymorphic contractable (Bookings).
        $contractable = $contract->contractable;
        if (!($contractable instanceof Bookings)) {
            abort(404);
        }

        $band = $contractable->band;
        if (!$band) {
            abort(404);
        }

        // Authorize: user must belong to the band (owner or member). Subs are
        // intentionally excluded — contracts carry signer PII and money info
        // they shouldn't see (matches indexForUser's bands() vs allBands() rule).
        $user = $request->user();
        if (!$user->bands()->contains('id', $band->id)) {
            abort(403);
        }

        return response()->json(['history' => $contract->auditTrail()]);
    }

    public function payout(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        // Authorize: user must belong to the band (owner or member). Subs are
        // intentionally excluded — payout data carries money/PII they shouldn't
        // see (matches indexForUser's bands() vs allBands() rule).
        $user = $request->user();
        if (!$user->bands()->contains('id', $band->id)) {
            abort(403);
        }

        abort_unless($booking->band_id === $band->id, 404);

        $payout = $this->getOrCreatePayout($booking, $band);

        $booking->load([
            'events.eventMembers.rosterMember',
            'events.eventMembers.user',
        ]);

        $adjustedTotal = $payout->adjusted_amount_float;
        // Individual adjustments can pay people even when the gross is $0
        // (e.g. a tip as extra income on a free gig).
        $hasMemberAdjustments = $payout->memberAdjustments()->exists();

        // Use stored config if exists, otherwise fall back to active config.
        $config = null;
        if ($adjustedTotal > 0 || $hasMemberAdjustments) {
            if ($payout->payout_config_id) {
                $config = \App\Models\BandPayoutConfig::where('id', $payout->payout_config_id)
                    ->where('band_id', $band->id)
                    ->with(['band.paymentGroups.users'])
                    ->first();
            }

            // Fallback to active config if no stored config or stored config not found.
            if (!$config) {
                $config = \App\Models\BandPayoutConfig::where('band_id', $band->id)
                    ->where('is_active', true)
                    ->with(['band.paymentGroups.users'])
                    ->first();
            }
        }

        $result = ($config && ($adjustedTotal > 0 || $hasMemberAdjustments))
            ? $config->calculatePayouts(max($adjustedTotal, 0), null, $booking)
            : null;

        $events = $booking->events->map(fn ($e) => [
            'id' => $e->id,
            'label' => trim(($e->date ? $e->date->format('D M j') : '').($e->title ? ' · '.$e->title : '')),
            'value' => (string) $e->value,
            'members' => $e->eventMembers->map(fn ($m) => [
                'id' => $m->id,
                'user_id' => $m->user_id,
                'roster_member_id' => $m->roster_member_id,
                // Unregistered roster members keep their name on the roster.
                'name' => $m->name ?? $m->rosterMember?->display_name ?? optional($m->user)->name ?? '',
                'attendance_status' => $m->attendance_status,
            ])->values(),
        ])->values();

        $availableConfigs = \App\Models\BandPayoutConfig::where('band_id', $band->id)
            ->orderBy('is_active', 'desc')
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'is_active' => (bool) $c->is_active]);

        return response()->json([
            'payout' => [
                'id' => $payout->id,
                'base_amount' => (string) $payout->base_amount,
                'adjusted_amount' => (string) $payout->adjusted_amount,
                'payout_config_id' => $payout->payout_config_id,
            ],
            'config' => $config ? ['id' => $config->id, 'name' => $config->name, 'is_active' => (bool) $config->is_active] : null,
            'result' => $result,
            'adjustments' => $payout->adjustments->map(fn ($a) => [
                'id' => $a->id,
                'amount' => (string) $a->amount,
                'description' => $a->description,
                'notes' => $a->notes,
            ])->values(),
            'member_adjustments' => $payout->memberAdjustments()->with('creator')->get()
                ->map(fn ($a) => $this->formatMemberAdjustment($a))->values(),
            'adjustment_sources' => ($config ?? $this->resolvePayoutConfig($payout, $band))?->adjustmentSources()
                ?? [],
            'events' => $events,
            'available_configs' => $availableConfigs,
        ]);
    }

    public function storePayoutAdjustment(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        // Authorize: owner/member only — subs must not mutate payout data.
        $user = $request->user();
        if (!$user->bands()->contains('id', $band->id)) {
            abort(403);
        }

        abort_unless($booking->band_id === $band->id, 404);

        $validated = $request->validate([
            'amount' => 'required|numeric',
            'description' => 'required|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $payout = $this->getOrCreatePayout($booking, $band);
        $adjustment = $payout->adjustments()->create([
            'amount' => $validated['amount'],
            'description' => $validated['description'],
            'notes' => $validated['notes'] ?? null,
            'created_by' => $user->id,
        ]);
        $payout->recalculateAdjustedAmount();

        activity()
            ->performedOn($booking)
            ->causedBy($user)
            ->withProperties([
                'adjustment_id' => $adjustment->id,
                'amount' => $validated['amount'],
                'description' => $validated['description'],
            ])
            ->log('payout_adjustment_added');

        return response()->json(['adjustment' => [
            'id' => $adjustment->id,
            'amount' => (string) $adjustment->amount,
            'description' => $adjustment->description,
            'notes' => $adjustment->notes,
        ]], 201);
    }

    public function destroyPayoutAdjustment(Request $request, Bands $band, Bookings $booking, \App\Models\PayoutAdjustment $adjustment): JsonResponse
    {
        // Authorize: owner/member only — subs must not mutate payout data.
        $user = $request->user();
        if (!$user->bands()->contains('id', $band->id)) {
            abort(403);
        }

        abort_unless($booking->band_id === $band->id, 404);

        $payout = $booking->payout;
        abort_unless($payout, 404, 'Payout not found');
        abort_unless($adjustment->payout_id === $payout->id, 403, 'Adjustment does not belong to this booking payout');

        $amount = $adjustment->amount;
        $description = $adjustment->description;

        $adjustment->delete();
        $payout->recalculateAdjustedAmount();

        activity()
            ->performedOn($booking)
            ->causedBy($user)
            ->withProperties([
                'amount' => $amount,
                'description' => $description,
            ])
            ->log('payout_adjustment_removed');

        return response()->json(['message' => 'Payout adjustment removed']);
    }

    /**
     * POST /bands/{band}/bookings/{booking}/payout/member-adjustments
     *
     * Moves money to one person on the booking (a tip, double pay for
     * covering a second part, a correction) and records where it comes from.
     */
    public function storeMemberAdjustment(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        abort_unless($booking->band_id === $band->id, 404);

        $validated = $request->validate([
            'event_member_id' => 'required|integer',
            'amount' => 'required|numeric|not_in:0|between:-1000000,1000000',
            'source' => ['required', 'string', \Illuminate\Validation\Rule::in(\App\Models\PayoutMemberAdjustment::SOURCES)],
            'source_node_id' => 'nullable|string|max:255|required_if:source,'.\App\Models\PayoutMemberAdjustment::SOURCE_PAYOUT_GROUP,
            'reason' => 'nullable|string|max:255',
        ]);

        $member = \App\Models\EventMember::whereIn('event_id', $booking->events()->pluck('id'))
            ->find($validated['event_member_id']);
        if (!$member) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'event_member_id' => 'That person is not on this booking.',
            ]);
        }

        $payout = $this->getOrCreatePayout($booking, $band);

        $nodeId = null;
        if ($validated['source'] === \App\Models\PayoutMemberAdjustment::SOURCE_PAYOUT_GROUP) {
            $nodeId = $validated['source_node_id'];
            $groups = collect($this->resolvePayoutConfig($payout, $band)?->adjustmentSources() ?? [])
                ->where('source', \App\Models\PayoutMemberAdjustment::SOURCE_PAYOUT_GROUP)
                ->pluck('node_id');
            if (!$groups->contains($nodeId)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'source_node_id' => 'That payout group is not in this booking\'s payout config.',
                ]);
            }
        }

        $adjustment = $payout->memberAdjustments()->create([
            'event_member_id' => $member->id,
            'user_id' => $member->user_id,
            'roster_member_id' => $member->roster_member_id,
            'recipient_name' => $member->display_name,
            'amount' => $validated['amount'],
            'source' => $validated['source'],
            'source_node_id' => $nodeId,
            'reason' => $validated['reason'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        activity()
            ->performedOn($booking)
            ->causedBy($request->user())
            ->withProperties([
                'member_adjustment_id' => $adjustment->id,
                'recipient' => $adjustment->recipient_name,
                'amount' => $validated['amount'],
                'source' => $adjustment->source,
                'reason' => $adjustment->reason,
            ])
            ->log('payout_member_adjustment_added');

        $this->refreshCalculationResult($payout, $band, $booking);

        return response()->json([
            'member_adjustment' => $this->formatMemberAdjustment($adjustment->load('creator')),
        ], 201);
    }

    /**
     * DELETE /bands/{band}/bookings/{booking}/payout/member-adjustments/{memberAdjustment}
     */
    public function destroyMemberAdjustment(Request $request, Bands $band, Bookings $booking, \App\Models\PayoutMemberAdjustment $memberAdjustment): JsonResponse
    {
        abort_unless($booking->band_id === $band->id, 404);

        $payout = $booking->payout;
        abort_unless($payout && $memberAdjustment->payout_id === $payout->id, 404);

        $memberAdjustment->delete();

        activity()
            ->performedOn($booking)
            ->causedBy($request->user())
            ->withProperties([
                'recipient' => $memberAdjustment->recipient_name,
                'amount' => $memberAdjustment->amount,
                'source' => $memberAdjustment->source,
                'reason' => $memberAdjustment->reason,
            ])
            ->log('payout_member_adjustment_removed');

        $this->refreshCalculationResult($payout, $band, $booking);

        return response()->json(['message' => 'Adjustment removed']);
    }

    /**
     * Recalculate the payout's cached calculation_result (read first by user
     * stats) so it reflects a just-changed individual adjustment.
     */
    private function refreshCalculationResult(\App\Models\Payout $payout, Bands $band, Bookings $booking): void
    {
        $config = $this->resolvePayoutConfig($payout, $band);
        if (!$config) {
            return;
        }

        $booking->unsetRelation('payout');
        $booking->load(['events.eventMembers.rosterMember', 'events.eventMembers.user']);

        $payout->calculation_result = $config->calculatePayouts(max($payout->adjusted_amount_float, 0), null, $booking);
        $payout->save();
    }

    private function formatMemberAdjustment(\App\Models\PayoutMemberAdjustment $a): array
    {
        return [
            'id' => $a->id,
            'event_member_id' => $a->event_member_id,
            'user_id' => $a->user_id,
            'recipient_name' => $a->recipient_name,
            'amount' => (string) $a->amount,
            'source' => $a->source,
            'source_node_id' => $a->source_node_id,
            'reason' => $a->reason,
            'created_by' => $a->creator?->name,
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    /**
     * The config this booking's payout is calculated with: the one stored on
     * the payout, else the band's active config.
     */
    private function resolvePayoutConfig(\App\Models\Payout $payout, Bands $band): ?\App\Models\BandPayoutConfig
    {
        $config = null;
        if ($payout->payout_config_id) {
            $config = \App\Models\BandPayoutConfig::where('id', $payout->payout_config_id)
                ->where('band_id', $band->id)
                ->first();
        }

        return $config ?? \App\Models\BandPayoutConfig::where('band_id', $band->id)
            ->where('is_active', true)
            ->first();
    }

    public function updatePayoutConfiguration(Request $request, Bands $band, Bookings $booking): JsonResponse
    {
        // Authorize: owner/member only — subs must not mutate payout data.
        $user = $request->user();
        if (!$user->bands()->contains('id', $band->id)) {
            abort(403);
        }

        abort_unless($booking->band_id === $band->id, 404);

        $validated = $request->validate(['payout_config_id' => 'required|exists:band_payout_configs,id']);

        $payout = $this->getOrCreatePayout($booking, $band);
        $config = \App\Models\BandPayoutConfig::where('id', $validated['payout_config_id'])
            ->where('band_id', $band->id)
            ->with(['band.paymentGroups.users'])
            ->firstOrFail();

        $booking->load(['events.eventMembers.rosterMember', 'events.eventMembers.user']);

        $payout->payout_config_id = $config->id;
        $adjustedTotal = $payout->adjusted_amount_float;
        $result = ($adjustedTotal > 0 || $payout->memberAdjustments()->exists())
            ? $config->calculatePayouts(max($adjustedTotal, 0), null, $booking)
            : null;
        $payout->calculation_result = $result;
        $payout->save();

        activity()
            ->performedOn($booking)
            ->causedBy($user)
            ->withProperties([
                'config_id' => $config->id,
                'config_name' => $config->name,
            ])
            ->log('payout_configuration_updated');

        return response()->json(['result' => $result]);
    }

    public function updateMemberAttendance(Request $request, Bands $band, Bookings $booking, Events $event, int $member): JsonResponse
    {
        // Authorize: owner/member only — subs must not mutate attendance data.
        $user = $request->user();
        if (!$user->bands()->contains('id', $band->id)) {
            abort(403);
        }

        abort_unless($booking->band_id === $band->id, 404);

        if ($event->eventable_type !== Bookings::class || $event->eventable_id !== $booking->id) {
            return response()->json(['error' => 'Event does not belong to this booking.'], 404);
        }

        $validated = $request->validate([
            'attendance_status' => 'required|in:confirmed,attended,absent,excused',
        ]);

        $eventMember = EventMember::where('id', $member)
            ->where('event_id', $event->id)
            ->firstOrFail();

        $eventMember->update(['attendance_status' => $validated['attendance_status']]);

        return response()->json(['member' => [
            'id' => $eventMember->id,
            'attendance_status' => $eventMember->attendance_status,
        ]]);
    }

    private function getOrCreatePayout(Bookings $booking, Bands $band): \App\Models\Payout
    {
        if ($booking->payout) {
            return $booking->payout;
        }
        $baseAmount = $booking->total_event_value;
        return $booking->payout()->create([
            'band_id' => $band->id,
            'base_amount' => $baseAmount,
            'adjusted_amount' => $baseAmount,
        ]);
    }
}
