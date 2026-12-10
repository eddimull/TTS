<?php

namespace App\Services\Mobile;

use App\Services\PaymentDueService;
use App\Models\Bookings;
use App\Models\Events;
use App\Models\Payments;
use App\Services\Mobile\TokenService;

class BookingFormatter
{
    public function __construct(private readonly LodgingService $lodgingService)
    {
    }

    public function format(Bookings $booking): array
    {
        $base = [
            'id'              => $booking->id,
            'name'            => $booking->name,
            'event_count'     => $booking->event_count,
            'start_date'      => $booking->start_date?->format('Y-m-d'),
            'end_date'        => $booking->end_date?->format('Y-m-d'),
            'venue_summary'   => $booking->venue_summary,
            'is_multi_event'  => $booking->is_multi_event,
            'status'          => $booking->status,
            'price'           => (string) $booking->price,
            'total_duration'  => (float) $booking->total_duration,
            'event_type_id'   => $booking->event_type_id,
            'notes'           => $booking->notes,
            'amount_paid'     => (string) $booking->amount_paid,
            'amount_due'      => (string) $booking->amount_due,
            'deposit_type'             => $booking->deposit_type,
            'deposit_value'            => (string) $booking->deposit_value,
            'expected_deposit_amount'  => (string) $booking->expected_deposit_amount,
            'is_paid'         => (bool) $booking->is_paid,
            'write_off'       => $booking->writeOffSummary(),
            'contract_option' => $booking->contract_option,
            'band'            => $booking->band ? [
                'id'          => $booking->band->id,
                'name'        => $booking->band->name,
                'is_personal' => (bool) $booking->band->is_personal,
                'logo_url'    => TokenService::resolveLogoUrl($booking->band->logo),
                'address'     => $booking->band->address,
                'city'        => $booking->band->city,
                'state'       => $booking->band->state,
                'zip'         => $booking->band->zip,
                'logo'        => $booking->band->logo,
            ] : null,
            'contacts'        => $this->formatContacts($booking->contacts),
            'events'          => $booking->relationLoaded('events')
                ? $booking->events->map(fn ($e) => $this->formatEvent($e))->values()->all()
                : [],
            'contract' => null,
            'payment_due' => null,
            'payments'  => [],
            // Only populated when the caller eager-loads `lodgings` (the detail
            // endpoint does). format() is shared with the booking *list*
            // endpoints, so an unconditional query here would be an N+1 —
            // same relationLoaded() guard the events/contract/payments keys use.
            'lodgings'  => $booking->relationLoaded('lodgings')
                ? $booking->lodgings->map(fn ($l) => $this->lodgingService->formatSummary($l))->values()->all()
                : [],
        ];

        // Only when the caller eager-loads the contract: format() also serves
        // the list endpoints, where reading it unconditionally would be an N+1.
        if ($booking->relationLoaded('contract') && $booking->contract) {
            $base['payment_due'] = app(PaymentDueService::class)->stateFor($booking);

            $c = $booking->contract;
            $base['contract'] = [
                'id'           => $c->id,
                'status'       => $c->status,
                'asset_url'    => $c->asset_url,
                'envelope_id'  => $c->envelope_id,
                'custom_terms' => $c->custom_terms,
                'buyer_name_override' => $c->buyer_name_override,
                'balance_due_days' => $c->balance_due_days,
                'updated_at'   => $c->updated_at?->toIso8601String(),
            ];
        }

        if ($booking->relationLoaded('payments')) {
            $base['payments'] = $booking->payments
                ->map(fn ($p) => $this->formatPayment($p))
                ->values()->all();
        }

        return $base;
    }

    public function formatEvent(Events $event): array
    {
        return [
            'id'            => $event->id,
            'key'           => $event->key,
            'title'         => $event->title,
            'date'          => $event->date?->format('Y-m-d'),
            'start_time'    => $event->start_time?->format('H:i'),
            'end_time'      => $event->end_time?->format('H:i'),
            'venue_name'    => $event->venue_name,
            'venue_address' => $event->venue_address,
            'price'         => $event->price !== null ? (string) $event->price : null,
        ];
    }

    public function formatForFinance(Bookings $booking): array
    {
        return [
            'id'             => $booking->id,
            'name'           => $booking->name ?? '',
            'event_count'    => $booking->event_count,
            'start_date'     => $booking->start_date?->format('Y-m-d') ?? '',
            'end_date'       => $booking->end_date?->format('Y-m-d') ?? '',
            'venue_summary'  => $booking->venue_summary ?? '',
            'is_multi_event' => $booking->is_multi_event,
            'status'         => $booking->status ?? '',
            'price'         => (string) $booking->price,
            'amount_paid'   => (string) $booking->amount_paid,
            'amount_due'    => (string) $booking->amount_due,
            'is_paid'       => (bool) $booking->is_paid,
            'write_off'     => $booking->writeOffSummary(),
        ];
    }

    public function formatContacts($contacts): array
    {
        return $contacts->map(fn ($c) => [
            'id'         => $c->id,
            'bc_id'      => $c->pivot->id ?? null,
            'contact_id' => $c->id,
            'name'       => $c->name,
            'email'      => $c->email,
            'phone'      => $c->phone,
            'role'       => $c->pivot->role ?? null,
            'title'      => $c->pivot->title ?? null,
            'is_primary' => (bool) ($c->pivot->is_primary ?? false),
            'can_login'  => (bool) $c->can_login,
        ])->values()->all();
    }

    public function formatPayment(Payments $payment): array
    {
        return [
            'id'           => $payment->id,
            'name'         => $payment->name,
            'amount'       => (string) $payment->amount,
            'date'         => $payment->date?->format('Y-m-d'),
            'payment_type' => $payment->payment_type instanceof \App\Enums\PaymentType
                              ? $payment->payment_type->value
                              : $payment->payment_type,
            'status'       => $payment->status,
        ];
    }
}
