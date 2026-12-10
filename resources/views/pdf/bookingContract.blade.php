@extends('layouts.PDF', ['bodyStyle' => 'size: legal; width: 1200px;', 'contentClasses' => ''])
@section('content')
@php
    // `signers` (collection, in PandaDoc role order signer1, signer2, ...) is
    // what getContractPdf() passes; a lone `signer` is still accepted.
    $signers = collect($signers ?? (isset($signer) ? [$signer] : []))->filter()->values();
    $hasBuyerOverride = $booking->contract && filled($booking->contract->buyer_name_override);
    $buyerName = $hasBuyerOverride
        ? $booking->contract->buyer_name_override
        : \Illuminate\Support\Arr::join($signers->pluck('name')->all(), ', ', ' and ');
    // Always render at least one signature block so a preview without
    // contacts still has a signature line.
    $signatureBlocks = $signers->isNotEmpty() ? $signers : collect([null]);
    $depositAmount = (float) $booking->expected_deposit_amount;
    $hasDeposit = $depositAmount > 0;
    $contractTerms = $booking->contract ?? new \App\Models\Contracts();
    $balanceDueDays = $contractTerms->balanceDueDays();
    $balanceDueClause = $contractTerms->balanceDueClause();
    // "Devon Hyde, President/CEO" when the signer has a title on this booking.
    $signerLabel = fn ($contact) => $contact
        ? $contact->name . (filled($contact->pivot?->title) ? ', ' . $contact->pivot->title : '')
        : null;
@endphp
<x-pdf.contractHeader>
    <img
        src="{{ $logoDataUri }}"
        alt="Band Logo"
        class="max-w-[200px] max-h-[100px] mx-auto" />
</x-pdf.contractHeader>
<x-pdf.section>
    <strong>{{ $booking->band->name }}</strong> (hereinafter referred to as "Artist"), enter into this Agreement
    with <strong>{{ $buyerName }}</strong> (hereinafter referred to as "Buyer"), for the engagement of a live musical performance
    (hereinafter referred to as the "Venue"), subject to the following conditions:
</x-pdf.section>
<x-pdf.section>
    <div class="mb-4">
        <h2 class="text-xl font-bold mb-2">
            Details of engagement:
        </h2>
        <ul class="list-disc pl-5">
            @if ($booking->is_multi_event)
                <li>
                    <span class="font-bold">Performances:</span>
                    <ul class="list-disc pl-5">
                        @foreach($booking->events->sortBy(['date', 'id']) as $event)
                            <li>
                                {{ $event->date->format('D n/j/Y') }} —
                                {{ $event->title }}
                                @if($event->venue_name)
                                    at {{ $event->venue_name }}
                                @endif
                                @if($event->start_time && $event->end_time)
                                    ({{ \Carbon\Carbon::parse($event->start_time)->format('g:i A') }} – {{ \Carbon\Carbon::parse($event->end_time)->format('g:i A') }})
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </li>
                <li><span class="font-bold">Total Performance Length:</span> {{ $booking->total_duration }} hours</li>
                <li><span class="font-bold">Sound Check Time:</span> at least 1 hour before each performance</li>
            @else
                <li><span class="font-bold">Date:</span> {{ $booking->start_date ? $booking->start_date->format('m/d/Y') : 'TBD' }}</li>
                <li><span class="font-bold">Performance Length:</span> {{ $booking->total_duration }} hours</li>
                <li><span class="font-bold">Sound Check Time:</span> at least 1 hour before performance</li>
                <li><span class="font-bold">Venue:</span> {{ $booking->venue_summary ?? 'TBD' }}</li>
            @endif
            <li>
                <span class="font-bold">Point(s) of Contact:</span>
                <ul class="list-disc pl-5">
                    @foreach($booking->contacts as $contact)
                    <li>{{ $contact['name'] }} - {{ $contact['email'] }}</li>
                    @endforeach
                </ul>
            </li>
        </ul>
    </div>
</x-pdf.section>
<x-pdf.section>
    <x-pdf.contractSectionHeader>
        Contract Information - {{$booking->name}}
    </x-pdf.contractSectionHeader>
    <div class="my-3">
        <p class="text-lg font-bold my-2 uppercase">Compensation and deposit</p>
        <p class="mb-3">Buyer will pay a total of <span class="font-bold">${{ number_format($booking->price,2) }}</span> to Artist as compensation for Artist’s performance.</p>
        @if ($hasDeposit)
        <p class="mb-3">Buyer will pay a deposit of <span class="font-bold">${{ number_format($depositAmount, 2) }}</span>, within three weeks of the execution of this Agreement. The deposit
            is non-refundable after execution of this contract. The deposit shall be made payable to <strong>{{ $booking->band->name }}</strong> and
            shall be in form of <strong>check, money order, Venmo, cashier’s check, invoice, or credit card
                (additional fees may apply)</strong>. If the Buyer pays the Deposit by check, which should be mailed to:</p>
        <div class="mb-3">
            <ul>
                <li>{{ $booking->band->name }}</li>
                <li>{{ $booking->band->address }}</li>
                <li>{{ $booking->band->city }}, {{ $booking->band->state }} {{ $booking->band->zip }}</li>
            </ul>
        </div>
        @endif
        <p class="mb-3">
            Buyer shall pay the {{ $hasDeposit ? 'remaining' : 'full' }} gross compensation of <span class="font-bold">${{ number_format((float) $booking->price - $depositAmount, 2) }}</span> {{ $balanceDueClause }}.
            @if ($balanceDueDays === 0)
            <strong>Payment shall be made to {{ $booking->band->name }} by check, money order, cashier's check, Invoice, Venmo, or credit card
                on the day of the Performance. (Additional fees may apply to credit card payments.)</strong>
            @else
            <strong>If Buyer elects to pay via check, money order, or cashier's check, payment shall be made to
                {{ $booking->band->name }} and must be received {{ $balanceDueClause }}. If Buyer
                elects to pay via Invoice, Venmo, or credit card, payment shall be made to {{ $booking->band->name }}
                {{ $balanceDueClause }}. (Additional fees may apply to credit card payments.)</strong>
            @endif
            In the event
            that Buyer requests that Artist perform past the end time set forth in this Agreement, and Artist chooses
            to continue performing, Buyer shall pay Artist <strong>${{ $booking->total_duration > 0 && $booking->event_count > 0 ? number_format(($booking->price / $booking->total_duration) * 1.5 / $booking->event_count, 2) : '0.00' }}</strong> directly for each additional sixty minutes of the
            Performance, limited to one additional hour, payable immediately following the Performance.
        </p>
    </div>
</x-pdf.section>
@foreach($booking->contract->custom_terms as $term)
<x-pdf.section>
    <x-pdf.contractSectionHeader>
        {{$term['title']}}
    </x-pdf.contractSectionHeader>
    <div class="my-3">
        {!! $term['content'] !!}
    </div>
</x-pdf.section>
@endforeach
@if ($booking->event_type_id === 1)
<x-pdf.section>
    <div class="my-3">
        <p class="text-lg font-bold my-2 uppercase">SPECIAL INSTRUCTIONS</p>
        <p class="mb-3"><span class="underline">Song/Artist Request</span>: TBD Buyer must provide song suggestions and/or specic requests via questionnaire sent prior to the event. Suggested song lists shall be provided no later than 30 days
            prior to the Performance. Specific Artist Request lists shall be provided no later than 60 days prior to
            Performance.
        </p>
        <p class="mb-3"><span class="underline">Break Music</span>: Artist provides break music</p>
        <p class="mb-3"><span class="underline">Attire</span>: Artist shall dress in SEMI-FORMAL. Please ask if there are any questions.</p>
        <p class="mb-3"><span class="underline">Stage, Performance Area, and Size of Event:</span> <br />Artist shall NOT be required to provide a stage on which to perform, unless otherwise agreed to in writing by
            Artist and Buyer. Additional fees may be incurred if Artist provides a stage.</p>
        <p class="mb-3"><span class="underline">Hospitality</span>:Vendor meals will be provided for Artist at discretion of buyer. TBD Guest(s) of Artist(s) are
            permitted.
        </p>
        <p class="mb-3"><span class="underline">Dances</span>: <span class="font-bold underline"> Exact versions must be provided by buyer no later than 30 days prior to the performance.
            </span> FIRST DANCE, FATHER BRIDE, MOTHER GROOM, MONEY DANCE, GARTER</p>
        <p class="mb-3 underline font-bold">-All special dances will be determined by Buyer no later than 30 days prior to performance.</p>
    </div>
</x-pdf.section>
@endif
<x-pdf.section>
    <div class="mt-8">
        <p class="font-bold">
            Buyer
        </p>
        <p>I Agree to the terms and conditions of this contract</p>
        @foreach ($signatureBlocks as $blockSigner)
            <div class="{{ $loop->first ? '' : 'mt-8' }}" style="page-break-inside: avoid;">
                <div>
                    <strong class="underline">{{ $hasBuyerOverride ? $buyerName : ($signerLabel($blockSigner) ?? $buyerName) }}</strong> - <strong>{{ date('m/d/Y') }}</strong>
                </div>
                @if ($hasBuyerOverride && $blockSigner)
                    <div>
                        By: <strong>{{ $signerLabel($blockSigner) }}</strong>, on behalf of {{ $buyerName }}
                    </div>
                @endif
                <br />
                <br />
                <div>
                    <span>Signature:</span>
                    <div> {signature:{{ \App\Models\Contracts::signerRole($loop->index) }}___________________________}</div>
                </div>
            </div>
        @endforeach

    </div>
</x-pdf.section>
@endsection