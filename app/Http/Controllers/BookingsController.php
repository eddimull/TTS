<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Inertia\Inertia;
use App\Models\Bands;
use App\Models\Events;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\EventTypes;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\BookingContacts;
use App\Services\InvoiceServices;
use App\Services\MediaLibraryService;
use App\Events\PaymentWasReceived;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Response;
use App\Http\Requests\DownloadBookingContractRequest;
use App\Http\Requests\StoreBookingsRequest;
use App\Http\Requests\UpdateBookingsRequest;
use App\Http\Requests\UpdateBookingEventRequest;
use App\Http\Requests\StoreBookingPaymentRequest;
use App\Http\Requests\UploadBookingContractRequest;
use App\Http\Requests\BookingContact as BookingContactRequest;
use App\Services\BookingActivityService;
use App\Services\ContactPortalService;
use App\Services\QuestionnaireResponsePresenter;
use App\Notifications\ContactPortalAccessGranted;

class BookingsController extends Controller
{
    public function __construct(private QuestionnaireResponsePresenter $presenter)
    {
    }

    public function index(Bands $band = null)
    {
        if (app()->environment('local'))
        {
            ini_set('memory_limit', '2048M');
        }
        $user = Auth::user();
        $userBands = $user->bands();
        if ($band && !$userBands->contains($band))
        {
            abort(403, 'Unauthorized action.');
        }

        $bookings = $band ? $band->bookings() : Bookings::whereIn('band_id', $userBands->pluck('id'));

        $bookings = $bookings->whereHas('events', function ($q) {
                $q->where('date', '>=', Carbon::now()->subMonths(6));
            })
            ->with([
                'contract',
                'contacts',
                'events' => function ($query) {
                    $query->select('id', 'eventable_type', 'eventable_id', 'date', 'venue_name', 'start_time');
                },
            ])
            ->get();


        return Inertia::render('Bookings/Index', [
            'bookings' => $bookings,
            'bands' => $userBands,
        ]);
    }

    public function create(Bands $band)
    {
        $eventTypes = EventTypes::all();
        $bookingDetails = $band->bookings()
            ->with(['eventType', 'events'])
            ->where('status', '!=', 'cancelled')
            ->get()
            ->keyBy(fn ($booking) => $booking->start_date?->format('Y-m-d') ?? '')
            ->map(function ($booking) {
                $primaryEvent = $booking->events->first();
                return [
                    'name' => $booking->name,
                    'event_type' => $booking->eventType->name ?? 'Unknown',
                    'start_time' => $primaryEvent?->start_time?->format('H:i'),
                    'status' => $booking->status,
                ];
            });
        
        // Derive booked dates from the primary events (date column moved to events)
        $bookedDates = $bookingDetails->keys()->filter()->values()->toArray();

        return Inertia::render('Bookings/Create', [
            'band' => $band,
            'eventTypes' => $eventTypes,
            'bookedDates' => $bookedDates,
            'bookingDetails' => $bookingDetails,
        ]);
    }

    public function store(StoreBookingsRequest $request, Bands $band)
    {
        $bookingFields = collect($request->validated())->except([
            'date', 'start_time', 'end_time', 'venue_name', 'venue_address',
        ])->toArray();

        $booking = $band->bookings()->create($bookingFields);

        if ($booking->contract_option === 'none')
        {
            $booking->status = 'confirmed';
            $booking->save();
        }

        $booking->contract()->create([
            'author_id' => Auth::id(),
            'custom_terms' => Storage::disk('local')->json('contract/InitialTerms.json'),
        ]);
        // TODO need to refactor this outside of the controller
        // Get default roster for the band
        $defaultRoster = $band->defaultRoster;

        // Build event payload from VALIDATED values, not from $booking (those
        // columns are gone) nor from raw request input. The booking form submits
        // start_time + duration and no end_time; StoreBookingsRequest::validated()
        // derives end_time from start_time + duration. Reading $request->input()
        // here would instead return the placeholder '00:00' that
        // prepareForValidation() injects, pinning every generated event to
        // midnight.
        $validated    = $request->validated();
        $eventDate    = $validated['date'];
        $eventStart   = $validated['start_time'];
        $eventEnd     = $validated['end_time'];
        $venueName    = $validated['venue_name'] ?? null;
        $venueAddress = $validated['venue_address'] ?? null;

        $startDateTime = \Carbon\Carbon::parse($eventDate . ' ' . $eventStart);

        $event = [
            'event_type_id' => $booking->event_type_id,
            'key' => Str::uuid(),
            'title' => $booking->name,
            'date' => $eventDate,
            'start_time' => $eventStart,
            'end_time' => $eventEnd,
            'venue_name' => $venueName,
            'venue_address' => $venueAddress,
            'roster_id' => $defaultRoster?->id,
            'additional_data' => [
                // Note: no 'End Time' marker here. The event's end is the
                // canonical end_time column (also shown as the End Time pin in
                // the timeline and used for the Google Calendar event end); a
                // free-form marker would just duplicate it.
                'times' => [
                    ['title' => 'Load In', 'time' => $startDateTime->copy()->subHours(4)->format('Y-m-d H:i')],
                    ['title' => 'Soundcheck', 'time' => $startDateTime->copy()->subHours(3)->format('Y-m-d H:i')],
                    ['title' => 'Quiet', 'time' => $startDateTime->copy()->subHours(1)->format('Y-m-d H:i')],
                ],
                'backline_provided' => false,
                'production_needed' => true,
                'color' => 'TBD',
                'public' => true,
                'outside' => false,
            ]
        ];

        if ($booking->event_type_id === 1)
        {
            $event['additional_data']['wedding']['onsite'] = true;
            $event['additional_data']['wedding']['dances'] = [
                ['title' => 'first_dance', 'data' => 'TBD',],
                ['title' => 'father_daughter', 'data' => 'TBD',],
                ['title' => 'mother_son', 'data' => 'TBD',],
                ['title' => 'money_dance', 'data' => 'TBD',],
                ['title' => 'bouquet_garter', 'data' => 'TBD']
            ];
            $event['additional_data']['times'][] = ['title' => 'Ceremony', 'time' => $startDateTime->copy()->format('Y-m-d H:i')];
            $event['additional_data']['onsite'] = true;
            $event['additional_data']['public'] = false;
        }

        $createdEvent = $booking->events()->create($event);

        // Auto-create media folder for event if portal access is enabled
        if ($booking->enable_portal_media_access && $createdEvent->enable_portal_media_access) {
            $mediaService = app(MediaLibraryService::class);
            $folderPath = $mediaService->createEventFolder($createdEvent);
            $createdEvent->update(['media_folder_path' => $folderPath]);
        }

        // Set event value to booking price (for first event)
        $this->redistributeEventValues($booking->fresh());

        return redirect()->route('Booking Details', [$band, $booking]);
    }

    public function show(Bands $band, Bookings $booking)
    {
        // Load all necessary relationships for a comprehensive view
        $booking->load([
            'band',
            'eventType',
            'contacts' => function ($query) {
                $query->orderBy('is_primary', 'desc');
            },
            'payments' => function ($query) {
                $query->orderBy('date', 'desc');
            },
            'payments.invoice',
            'payments.payer',
            'payments.user',
            'contract',
            'events' => function ($query) {
                $query->orderBy('date', 'desc');
            },
            'events.eventable',
            'events.eventMembers.bandRole',
            'events.eventMembers.rosterMember.bandRole',
            'events.eventMembers.rosterMember.user',
            'events.eventMembers.user',
        ]);
        
        // Append calculated financial attributes for frontend consumption
        $booking->append(['amountPaid', 'amountLeft']);
        
        // Get recent activity history
        $activityService = new \App\Services\BookingActivityService();
        $recentActivities = $activityService->getBookingTimeline($booking)->take(10);
        
        // Payout estimate: shared read-only semantics (stored config, adjusted
        // total) so every surface shows the same band cut — see
        // App\Services\BookingPayoutEstimator.
        $payoutConfig = null;
        $payoutResult = null;

        if ($booking->price > 0) {
            $estimate = app(\App\Services\BookingPayoutEstimator::class)->estimate($booking, $band->id);
            $payoutConfig = $estimate['config'];
            $payoutResult = $estimate['result'];
        }
        
        $questionnaireInstances = $booking->questionnaireInstances()
            ->with([
                'recipientContact:id,name',
                'sentByUser:id,name',
                'questionnaire:id,name,slug',
                'fields' => fn ($q) => $q->orderBy('position'),
                'responses',
            ])
            ->orderByDesc('sent_at')
            ->get();

        $songLookup = $this->presenter->songLookup($questionnaireInstances, $band->id);

        $questionnaireInstances = $questionnaireInstances->map(fn ($i) => [
            'id' => $i->id,
            'name' => $i->name,
            'status' => $i->status,
            'sent_at' => $i->sent_at?->format('M j, Y'),
            'sent_by_name' => $i->sentByUser?->name,
            'submitted_at' => $i->submitted_at?->format('M j, Y'),
            'recipient_name' => $i->recipientContact->name ?? 'Unknown',
            'fields' => $i->fields->map(fn ($f) => [
                'id' => $f->id,
                'type' => $f->type,
                'label' => $f->label,
                'required' => (bool) $f->required,
                'settings' => $f->settings,
            ])->values(),
            'responses' => $i->responses->mapWithKeys(fn ($r) => [
                $r->instance_field_id => ['value' => $r->value],
            ]),
            'song_lookup' => $songLookup,
        ]);

        $availableQuestionnaires = $band->questionnaires()
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        // Structured lodging records (the `lodgings` table) — NOT the legacy
        // freeform additional_data->lodging blob.
        //
        // No sub-gating needed here (unlike Events/Show): this route is behind
        // the `booking.access` middleware, which admits only band owners and
        // members and 403s everyone else — subs never reach this page.
        $lodgings = $booking->lodgings()
            ->withCount(['rooms', 'attachments'])
            ->orderBy('check_in_at')
            ->get()
            ->map(fn ($l) => app(\App\Services\Mobile\LodgingService::class)->formatSummary($l))
            ->values();

        return Inertia::render('Bookings/Show', [
            'booking' => $booking,
            'band' => $band,
            'contacts' => $booking->contacts,
            'lodgings' => $lodgings,
            'payments' => $booking->payments,
            'events' => $booking->events,
            'contract' => $booking->contract,
            'recentActivities' => $recentActivities,
            'payoutConfig' => $payoutConfig,
            'payoutResult' => $payoutResult,
            'questionnaireInstances' => $questionnaireInstances,
            'availableQuestionnaires' => $availableQuestionnaires,
            'unreadCommentCount' => $this->unreadCommentCount($booking),
        ]);
    }

    public function update(UpdateBookingsRequest $request, Bands $band, Bookings $booking)
    {
        $originalPrice = $booking->price;
        $booking->update($request->validated());

        if ($booking->wasChanged('price')) {
            \Log::info("Booking price changed from {$originalPrice} to {$booking->price} for booking ID: {$booking->id}, redistributing event values");
            $this->redistributeEventValues($booking);
        }

        return redirect()->back()->with('successMessage', "$booking->name has been updated.");
    }

    public function contacts(Bands $band, Bookings $booking)
    {
        $booking->load('contacts');

        // If bookingHistory is protected/hidden, make it visible after loading
        $booking->contacts->each(function ($contact)
        {
            $contact->append('booking_history');
        });

        return Inertia::render('Bookings/Contacts', [
            'booking' => $booking,
            'band' => $band,
            'unreadCommentCount' => $this->unreadCommentCount($booking),
        ]);
    }

    public function storeContact(BookingContactRequest $request, Bands $band, Bookings $booking)
    {
        // Contacts are per band (unique band_id + email): never match another
        // band's contact with the same email.
        $contact = Contacts::firstOrCreate(
            ['band_id' => $band->id, 'email' => $request->email],
            $request->only(['name', 'phone'])
        );

        $booking->contacts()->syncWithoutDetaching([
            $contact->id => $request->only(['role', 'title', 'is_primary', 'notes', 'additional_info'])
        ]);
        // Pivot syncs skip model events; signal the booking explicitly.
        $booking->broadcastRefresh();
        return redirect()->back()->with('successMessage', "{$request->name} has been added.");
    }

    public function updateContact(BookingContactRequest $request, Bands $band, Bookings $booking, BookingContacts $contact)
    {
        $contact->update($request->validated());
        $contact->contact->update(collect($request->validated())->only(['name', 'email', 'phone'])->filter()->toArray());
        return redirect()->back()->with('successMessage', "{$request->name} has been updated.");
    }

    public function destroyContact(Bands $band, Bookings $booking, BookingContacts $contact)
    {
        $contact->delete($contact);
        
        return redirect()->back()->with('successMessage', "{$contact->contact->name} has been removed from booking.");
    }



    public function finances(Bands $band, Bookings $booking)
    {
        $booking->load(['contacts', 'payments.invoice', 'payments.payer', 'payments.user', 'contract']);
        $booking->append(['amountPaid', 'amountLeft']);
        $booking->setAttribute('payment_due', app(\App\Services\PaymentDueService::class)->stateFor($booking));

        return Inertia::render('Bookings/Finances', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => $booking,
            'band' => $band,
            'payments' => $booking->payments,
            'paymentTypes' => \App\Enums\PaymentType::options()
        ]);
    }

    public function storePayment(StoreBookingPaymentRequest $request, Bands $band, Bookings $booking)
    {
        $paymentData = $request->validated();
        
        // Set the payer to the authenticated user
        $paymentData['payer_type'] = 'App\\Models\\User';
        $paymentData['payer_id'] = Auth::id();
        
        $payment = $booking->payments()->create($paymentData);
        event(new PaymentWasReceived($payment));
        return redirect()->back()->with('successMessage', 'Payment has been added.');
    }

    public function destroyPayment(Bands $band, Bookings $booking, $payment)
    {
        $booking->payments()->find($payment)->delete();
        return redirect()->back()->with('successMessage', 'Payment has been removed.');
    }

    public function receipt(Bands $band, Bookings $booking)
    {
        // $booking->payments = $booking->payments;

        $paymentPDF = $booking->getPaymentPdf();
        if ($paymentPDF === null)
        {
            // Handle the error, e.g., return an error response
            return response('Failed to generate PDF', 500);
        }

        // return response()->download('/tmp/test.pdf', 'test.pdf');

        return Response::streamDownload(
            function () use ($paymentPDF)
            {
                echo $paymentPDF;
            },
            Str::slug($booking->name . '_Receipt', '_') . '.pdf',
            [
                'Content-type' => 'application/pdf'
            ]
        );
    }

    public function paymentPDF(Bookings $booking)
    {
        return view('pdf.bookingPayment', ['booking' => $booking]);
    }

    public function downloadContract(DownloadBookingContractRequest $request, Bands $band, Bookings $booking)
    {
        try {
            $contractPDF = $booking->getContractPdf($request->signerContacts());
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'error' => 'Band address incomplete',
                'message' => $e->getMessage()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Contract generation failed',
                'message' => $e->getMessage()
            ], 500);
        }

        if ($contractPDF === null)
        {
            // Handle the error, e.g., return an error response
            return response('Failed to generate PDF', 500);
        }

        return Response::streamDownload(
            function () use ($contractPDF)
            {
                echo $contractPDF;
            },
            Str::slug($booking->name . '_Contract', '_') . '.pdf',
            [
                'Content-type' => 'application/pdf'
            ]
        );
    }

    public function destroy(Bands $band, Bookings $booking)
    {
        $booking->contacts()->detach();
        $booking->delete();

        return redirect()->route('Bookings Home')->with('successMessage', "{$booking->name} has been deleted.");
    }

    public function cancelBooking(Bands $band, Bookings $booking)
    {
        $booking->status = 'cancelled';
        $booking->save();
        return redirect()->route('Bookings Home')->with('successMessage', "{$booking->name} has been cancelled.");
    }

    public function contract(Bands $band, Bookings $booking)
    {
        $booking->contacts = $booking->contacts()->get();
        if (count($booking->contacts) === 0 && $booking->contract_option !== 'none')
        {
            return redirect()->route('Booking Contacts', [$band, $booking])->with('warningMessage', 'Please add a contact before generating a contract.');
        }
        $booking->contract = $booking->contract;
        $booking->duration = $booking->duration;

        return Inertia::render('Bookings/Contract', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => $booking,
            'band' => $band,
            'amendments' => $booking->contractAmendments()->with('author')->get()
                ->map(fn ($amendment) => $amendment->toSummaryArray())->values(),
            'amendmentEvents' => $booking->events()->orderBy('date')->orderBy('start_time')->get()
                ->map(fn ($event) => [
                    'id'         => $event->id,
                    'title'      => $event->title,
                    'date'       => $event->date?->format('Y-m-d'),
                    'start_time' => $event->start_time?->format('H:i'),
                    'end_time'   => $event->end_time?->format('H:i'),
                ])->values(),
        ]);
    }

    public function uploadContract(UploadBookingContractRequest $request, Bands $band, Bookings $booking)
    {
        $booking->storeContractPdf($request->file('pdf')->get(), signed: true);
        $booking->status = 'confirmed';
        $booking->save();
        return redirect()->back()->with('successMessage', 'Contract has been uploaded.');
    }

    public function events(Bands $band, Bookings $booking)
    {
        $booking->load([
            'events.attachments',
            'events.eventable',
            'events.eventMembers.rosterMember',
            'events.eventMembers.user',
            'questionnaireInstances.fields',
            'questionnaireInstances.responses',
            'questionnaireInstances.recipientContact:id,name',
            'questionnaireInstances.sentByUser:id,name',
        ]);

        $registry = app(\App\Services\QuestionnaireMappingRegistry::class);

        $questionnaireInstances = $booking->questionnaireInstances->map(fn ($i) => [
            'id' => $i->id,
            'name' => $i->name,
            'status' => $i->status,
            'sent_at' => $i->sent_at?->format('M j, Y'),
            'sent_by_name' => $i->sentByUser?->name,
            'submitted_at' => $i->submitted_at?->format('M j, Y'),
            'recipient_name' => $i->recipientContact->name ?? 'Unknown',
            'fields' => $i->fields->map(fn ($f) => [
                'id' => $f->id,
                'type' => $f->type,
                'label' => $f->label,
                'position' => $f->position,
                'mapping_target' => $f->mapping_target,
                'mapping_label' => $f->mapping_target ? $registry->label($f->mapping_target) : null,
            ]),
            'responses' => $i->responses->mapWithKeys(fn ($r) => [
                $r->instance_field_id => [
                    'value' => $r->value,
                    'applied_to_event_at' => $r->applied_to_event_at?->toIso8601String(),
                    'updated_at' => $r->updated_at->toIso8601String(),
                    'response_id' => $r->id,
                ],
            ]),
        ]);

        $events = $booking->events->map(function ($event) use ($questionnaireInstances) {
            $this->appendLastUpdatedBy($event);
            $this->appendFormattedAttachmentSizes($event);
            $event->roster_members = $this->formatRosterMembers($event);
            $event->questionnaire_instances = $questionnaireInstances;

            return $event;
        });

        return Inertia::render('Bookings/Events', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => $booking,
            'events' => $events
        ]);
    }

    public function lineup(Bands $band, Bookings $booking)
    {
        $booking->load(['events.roster', 'events.eventMembers.bandRole', 'events.eventMembers.rosterMember', 'events.eventMembers.user']);

        $events = $booking->events->map(function ($event) {
            $this->appendLastUpdatedBy($event);
            return $event;
        });

        return Inertia::render('Bookings/Lineup', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => $booking,
            'band' => $band,
            'events' => $events,
        ]);
    }

    public function media(Bands $band, Bookings $booking, MediaLibraryService $mediaLibraryService)
    {
        $booking->load(['events']);

        // Get the primary event for this booking (if exists)
        $event = $booking->events->first();

        // Get media files for this event folder
        $mediaFiles = [];
        $eventFolderPath = null;
        $enablePortalAccess = true;

        if ($event && $event->media_folder_path) {
            $eventFolderPath = $event->media_folder_path;
            $enablePortalAccess = $event->enable_portal_media_access ?? true;

            // Get media files in this event folder
            $mediaFiles = \App\Models\MediaFile::where('band_id', $band->id)
                ->where('folder_path', $eventFolderPath)
                ->with(['tags', 'uploader'])
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($media) {
                    return [
                        'id' => $media->id,
                        'filename' => $media->filename,
                        'title' => $media->title,
                        'media_type' => $media->media_type,
                        'file_size' => $media->file_size,
                        'url' => route('media.serve', $media),
                        'thumbnail_url' => $media->media_type === 'image' || $media->media_type === 'video'
                            ? route('media.thumbnail', $media)
                            : null,
                        'created_at' => $media->created_at,
                    ];
                });
        }

        return Inertia::render('Bookings/Media', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => $booking,
            'band' => $band,
            'event' => $event ? [
                'id' => $event->id,
                'title' => $event->title,
            ] : null,
            'mediaFiles' => $mediaFiles,
            'eventFolderPath' => $eventFolderPath,
            'enablePortalAccess' => $enablePortalAccess,
        ]);
    }

    public function updateOrCreateEvent(UpdateBookingEventRequest $request, Bands $band, Bookings $booking, Events $event = null)
    {
        $validatedData = $request->validated();
        $isNewEvent = !$event;

        // If $event is null, it means we're creating a new event
        if (!$event)
        {
            $event = $booking->events()->make([
                'event_type_id' => $booking->event_type_id,
                'key' => Str::uuid(),
            ]);
        }

        // Update or create the event
        $event->fill($validatedData);

        // If creating a new event and no roster_id provided, use the default roster
        if ($isNewEvent && !isset($validatedData['roster_id'])) {
            $defaultRoster = $band->defaultRoster;
            if ($defaultRoster) {
                $event->roster_id = $defaultRoster->id;
            }
        }

        $event->save();

        // If creating a new event and no value was provided, redistribute values evenly
        if ($isNewEvent && !isset($validatedData['value'])) {
            $this->redistributeEventValues($booking);
        }

        if ($request->boolean('silent') && !$event->wasRecentlyCreated)
        {
            return redirect()->back();
        }

        $message = $event->wasRecentlyCreated ? 'Event Created' : 'Event Updated';

        return redirect()->back()->with('successMessage', $message);
    }

    public function deleteEvent(Bands $band, Bookings $booking, Events $event)
    {
        if ($booking->events()->count() <= 1) {
            return redirect()->back()->withErrors([
                'event' => 'Cannot delete the last event of a booking. A booking must have at least one event.',
            ]);
        }

        $event->delete();

        // Redistribute values after deletion
        $this->redistributeEventValues($booking);

        return redirect()->back()->with('successMessage', 'Event Deleted');
    }

    /**
     * Redistribute the booking price evenly across all events
     * This ensures each event has a proportional value
     */
    private function redistributeEventValues(Bookings $booking): void
    {
        $events = $booking->events()->get();
        $eventCount = $events->count();

        if ($eventCount === 0) {
            return;
        }

        // Get the booking price as a float (Price cast returns formatted string)
        $bookingPrice = is_string($booking->price)
            ? floatval($booking->price)
            : $booking->price;

        // Calculate value per event in dollars (Price cast will convert to cents on save)
        $valuePerEvent = $bookingPrice / $eventCount;

        // Handle fractional cents by rounding
        // Use saveQuietly to prevent observer firing (avoid duplicate calendar syncs)
        foreach ($events as $index => $event) {
            // Round to 2 decimal places (cents precision)
            $event->value = round($valuePerEvent, 2);
            $event->saveQuietly();
        }

        if ($booking->payout) {
            $newBaseAmount = $booking->fresh()->total_event_value;
            $booking->payout->update(['base_amount' => $newBaseAmount]);

            $booking->payout->recalculateAdjustedAmount();

            \Log::info("Updated payout base_amount to {$newBaseAmount} for booking ID: {$booking->id}");
        }
    }

    public function storeInvoice(Bands $band, Bookings $booking, Request $request)
    {
        $data = $request->validate([
            'amount' => 'required|numeric',
            'contactId' => 'required|exists:contacts,id',
            'convenienceFee' => 'required|bool',
        ]);
        app(InvoiceServices::class)->createInvoice($booking, $data['amount'], $data['contactId'], $data['convenienceFee']);
    }

    /**
     * Display the activity history for a booking
     *
     * @param  Bands  $band
     * @param  Bookings  $booking
     * @return \Inertia\Response
     */
    public function payout(Bands $band, Bookings $booking)
    {
        $booking->load([
            'band',
            'eventType',
            'payout.adjustments',
            'events.eventMembers.bandRole',
            'events.eventMembers.rosterMember.bandRole',
            'events.eventMembers.rosterMember.user',
            'events.eventMembers.user',
        ]);

        $payout = $this->getOrCreatePayout($booking, $band);
        $adjustedTotal = $payout->adjusted_amount_float;

        // Load all available configurations for the band
        $availableConfigs = \App\Models\BandPayoutConfig::where('band_id', $band->id)
            ->orderBy('is_active', 'desc')
            ->orderBy('name')
            ->get(['id', 'name', 'is_active']);

        // Load payout configuration and calculate payouts
        $payoutConfig = null;
        $payoutResult = null;
        // Individual adjustments can pay people even when the gross is $0.
        $hasMemberAdjustments = $payout->memberAdjustments()->exists();

        if ($adjustedTotal > 0 || $hasMemberAdjustments) {
            // Use stored config if exists, otherwise use active config
            if ($payout->payout_config_id) {
                $payoutConfig = \App\Models\BandPayoutConfig::where('id', $payout->payout_config_id)
                    ->where('band_id', $band->id)
                    ->with(['band.paymentGroups.users'])
                    ->first();
            }

            // Fallback to active config if no stored config or stored config not found
            if (!$payoutConfig) {
                $payoutConfig = \App\Models\BandPayoutConfig::where('band_id', $band->id)
                    ->where('is_active', true)
                    ->with(['band.paymentGroups.users'])
                    ->first();
            }

            if ($payoutConfig) {
                // Calculate payouts with attendance data from all events
                $payoutResult = $payoutConfig->calculatePayouts(max($adjustedTotal, 0), null, $booking);

                // Store calculation result and config ID in payout record
                $payout->payout_config_id = $payoutConfig->id;
                $payout->calculation_result = $payoutResult;
                $payout->save();
            }
        }
        
        // Format events with attendance data
        $events = $booking->events->map(function ($event) {
            return [
                'id' => $event->id,
                'title' => $event->title,
                'date' => $event->date,
                'time' => $event->start_time?->format('H:i'),
                'members' => $event->eventMembers->map(function ($member) {
                    return [
                        'id' => $member->id,
                        'display_name' => $member->display_name,
                        'role' => $member->role ?? $member->rosterMember?->role,
                        'attendance_status' => $member->attendance_status,
                        'user_id' => $member->user_id,
                        'roster_member_id' => $member->roster_member_id,
                    ];
                }),
            ];
        });

        return Inertia::render('Bookings/Payout', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => $booking,
            'band' => $band,
            'payoutConfig' => $payoutConfig,
            'payoutResult' => $payoutResult,
            'payout' => $payout,
            'adjustments' => $payout->adjustments ?? [],
            'adjustedTotal' => $adjustedTotal,
            'events' => $events,
            'availableConfigs' => $availableConfigs,
        ]);
    }

    public function history(Bands $band, Bookings $booking)
    {
        $activityService = new BookingActivityService();
        $activities = $activityService->getBookingTimeline($booking);
        
        // Load booking with necessary relationships
        $booking->load('band', 'eventType', 'contacts', 'events');
        
        return Inertia::render('Bookings/History', [
            'unreadCommentCount' => $this->unreadCommentCount($booking),
            'booking' => [
                'id' => $booking->id,
                'name' => $booking->name,
                'start_date' => $booking->start_date?->format('Y-m-d'),
                'end_date' => $booking->end_date?->format('Y-m-d'),
                'event_count' => $booking->event_count,
                'is_multi_event' => $booking->is_multi_event,
                'venue_summary' => $booking->venue_summary,
                'status' => $booking->status,
                'price' => $booking->price,
                'band_name' => $booking->band->name,
                'event_type' => $booking->eventType->name ?? 'Unknown',
                'contacts_count' => $booking->contacts->count(),
                'amount_paid' => $booking->amount_paid,
            ],
            'band' => $band,
            'activities' => $activities,
        ]);
    }

    /**
     * Enable portal access for a contact
     *
     * @param  Bands  $band
     * @param  Bookings  $booking
     * @param  Request  $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function enableContactPortalAccess(Bands $band, Bookings $booking, Request $request)
    {
        $data = $request->validate([
            'contact_id' => 'required|exists:contacts,id',
        ]);

        $contact = Contacts::findOrFail($data['contact_id']);

        // Verify contact belongs to this booking
        if (!$booking->contacts->contains($contact->id)) {
            abort(403, 'Contact not associated with this booking.');
        }

        // Check if contact already has portal access
        if ($contact->can_login) {
            return redirect()->back()->with([
                'warningMessage' => $contact->name . ' already has portal access enabled.',
            ]);
        }

        // Use ContactPortalService to grant access (handles password generation, flag setting, and notification)
        $portalService = new ContactPortalService();

        try {
            $portalService->grantPortalAccess($contact, $booking);

            return redirect()->back()->with([
                'successMessage' => 'Portal access enabled for ' . $contact->name . '. An email with login instructions has been sent.',
            ]);
        } catch (\Exception $e) {
            // Log the error and return error message
            \Log::error('Failed to grant portal access', [
                'contact_id' => $contact->id,
                'error' => $e->getMessage()
            ]);

            return redirect()->back()->with([
                'errorMessage' => 'Failed to enable portal access for ' . $contact->name . '. Please try again.',
            ]);
        }
    }

    /**
     * Disable portal access for a contact
     *
     * @param  Bands  $band
     * @param  Bookings  $booking
     * @param  Request  $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function disableContactPortalAccess(Bands $band, Bookings $booking, Request $request)
    {
        $data = $request->validate([
            'contact_id' => 'required|exists:contacts,id',
        ]);

        $contact = Contacts::findOrFail($data['contact_id']);
        
        // Verify contact belongs to this booking
        if (!$booking->contacts->contains($contact->id)) {
            abort(404, 'Contact not associated with this booking.');
        }

        // Disable login access
        $contact->update([
            'can_login' => false,
        ]);

        return redirect()->back()->with('successMessage', 'Portal access disabled for ' . $contact->name);
    }

    /**
     * Get activity history for a booking (JSON API endpoint)
     *
     * @param  Bands  $band
     * @param  Bookings  $booking
     * @return \Illuminate\Http\JsonResponse
     */
    public function historyJson(Bands $band, Bookings $booking)
    {
        $activityService = new BookingActivityService();
        $activities = $activityService->getBookingTimeline($booking);
        
        return response()->json([
            'activities' => $activities,
        ]);
    }

    /**
     * Store a new payout adjustment
     */
    public function storePayoutAdjustment(Request $request, Bands $band, Bookings $booking)
    {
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
            'created_by' => Auth::id(),
        ]);

        // Recalculate adjusted amount
        $payout->recalculateAdjustedAmount();

        activity()
            ->performedOn($booking)
            ->causedBy(Auth::user())
            ->withProperties([
                'adjustment_id' => $adjustment->id,
                'amount' => $validated['amount'],
                'description' => $validated['description'],
            ])
            ->log('payout_adjustment_added');

        return redirect()->back()->with('successMessage', 'Payout adjustment added successfully');
    }

    /**
     * Delete a payout adjustment
     */
    public function destroyPayoutAdjustment(Bands $band, Bookings $booking, \App\Models\PayoutAdjustment $adjustment)
    {
        // Get the booking's payout
        $payout = $booking->payout;
        if (!$payout) {
            abort(404, 'Payout not found');
        }

        // Verify the adjustment belongs to this payout
        if ($adjustment->payout_id !== $payout->id) {
            abort(403, 'Adjustment does not belong to this booking payout');
        }

        $amount = $adjustment->amount;
        $description = $adjustment->description;

        $adjustment->delete();

        // Recalculate adjusted amount
        $payout->recalculateAdjustedAmount();

        activity()
            ->performedOn($booking)
            ->causedBy(Auth::user())
            ->withProperties([
                'amount' => $amount,
                'description' => $description,
            ])
            ->log('payout_adjustment_removed');

        return redirect()->back()->with('successMessage', 'Payout adjustment removed successfully');
    }

    /**
     * Update the payout configuration for a booking
     */
    public function updatePayoutConfiguration(Request $request, Bands $band, Bookings $booking)
    {
        $validated = $request->validate([
            'payout_config_id' => 'required|exists:band_payout_configs,id',
        ]);

        $payout = $this->getOrCreatePayout($booking, $band);
        $payoutConfig = \App\Models\BandPayoutConfig::where('id', $validated['payout_config_id'])
            ->where('band_id', $band->id)
            ->with(['band.paymentGroups.users'])
            ->firstOrFail();

        // Load booking relationships needed for payout calculation
        $booking->load([
            'events.eventMembers.rosterMember',
            'events.eventMembers.user',
        ]);

        // Update the payout configuration
        $payout->payout_config_id = $payoutConfig->id;

        // Recalculate payouts with the new configuration
        $adjustedTotal = $payout->adjusted_amount_float;
        if ($adjustedTotal > 0 || $payout->memberAdjustments()->exists()) {
            $payoutResult = $payoutConfig->calculatePayouts(max($adjustedTotal, 0), null, $booking);
            $payout->calculation_result = $payoutResult;
        }

        $payout->save();

        activity()
            ->performedOn($booking)
            ->causedBy(Auth::user())
            ->withProperties([
                'config_id' => $payoutConfig->id,
                'config_name' => $payoutConfig->name,
            ])
            ->log('payout_configuration_updated');

        return redirect()->back()->with('successMessage', 'Payout configuration updated successfully');
    }

    /**
     * Append last updated user info from activity log to the event.
     */
    private function appendLastUpdatedBy(Events $event): void
    {
        $lastActivity = $event->activities()
            ->where('description', 'updated')
            ->latest()
            ->first();

        if ($lastActivity && $lastActivity->causer) {
            $event->last_updated_by = [
                'id' => $lastActivity->causer->id,
                'name' => $lastActivity->causer->name,
            ];
        }
    }

    /**
     * Append formatted file sizes to event attachments.
     */
    private function appendFormattedAttachmentSizes(Events $event): void
    {
        if ($event->attachments) {
            $event->attachments->each(function ($attachment) {
                $attachment->formatted_size = $attachment->formattedSize;
            });
        }
    }

    /**
     * Format roster members with resolved roles.
     */
    private function formatRosterMembers(Events $event): \Illuminate\Support\Collection
    {
        // Ensure relationships are loaded
        $event->load(['eventMembers.bandRole', 'eventMembers.rosterMember.bandRole', 'eventMembers.user']);

        return $event->eventMembers->map(function ($eventMember) {
            return [
                'name' => $eventMember->display_name,
                'role' => $eventMember->role_name,
                'band_role_id' => $eventMember->band_role_id,
                'attendance' => $eventMember->attendance_status,
            ];
        })->sortBy('name')->values();
    }

    /**
     * Resolve the role for an event member with fallbacks.
     */
    private function resolveEventMemberRole($eventMember, Events $event): ?string
    {
        if ($eventMember->role) {
            return $eventMember->role;
        }

        if ($eventMember->rosterMember) {
            return $eventMember->rosterMember->role;
        }

        // Fallback: find role from current roster by user_id (for data integrity issues)
        if ($eventMember->user_id && $event->eventable) {
            $band = $event->eventable->band ?? null;
            if ($band) {
                $currentRosterMember = $band->rosters()
                    ->where('is_active', true)
                    ->with('members')
                    ->get()
                    ->flatMap(fn($roster) => $roster->members)
                    ->firstWhere('user_id', $eventMember->user_id);

                return $currentRosterMember?->role;
            }
        }

        return null;
    }

    /**
     * Get or create a payout record for a booking.
     */
    private function getOrCreatePayout(Bookings $booking, Bands $band): \App\Models\Payout
    {
        if ($booking->payout) {
            return $booking->payout;
        }

        // Use sum of event values instead of booking price for payout calculations
        $baseAmount = $booking->total_event_value;

        return $booking->payout()->create([
            'band_id' => $band->id,
            'base_amount' => $baseAmount,
            'adjusted_amount' => $baseAmount,
        ]);
    }

    /**
     * Unread comment count for the booking's thread, or null when the viewer
     * cannot see it (the layout hides the Comments button on null). Sent by
     * every booking tab so the button in BookingLayout is available on all
     * of them, not only the overview.
     */
    private function unreadCommentCount(Bookings $booking): ?int
    {
        return app(\App\Services\Chat\ConversationPresenter::class)
            ->unreadCountFor(Auth::user(), $booking);
    }
}
