@extends('layouts.PDF', ['bodyStyle' => 'size: legal; width: 1200px;', 'contentClasses' => ''])
@section('content')
@php
    /** @var \App\Models\ContractAmendment $amendment */
    /** @var \App\Models\Bookings $booking */
    $signers = collect($signers ?? [])->filter()->values();
    $contract = $booking->contract;
    $hasBuyerOverride = $contract && filled($contract->buyer_name_override);
    $buyerName = $hasBuyerOverride
        ? $contract->buyer_name_override
        : \Illuminate\Support\Arr::join($signers->pluck('name')->all(), ', ', ' and ');
    $signatureBlocks = $signers->isNotEmpty() ? $signers : collect([null]);
    $signedOn = $contract?->signed_at?->format('F j, Y');
    $eventChanges = $amendment->changeset['events'] ?? [];
    $priceChange = $amendment->changeset['price'] ?? null;
    $fmtTime = fn (?string $t) => \App\Models\ContractAmendment::formatTime($t);
    $hours = function (?string $start, ?string $end) {
        if (!$start || !$end) {
            return null;
        }
        $s = \Carbon\Carbon::createFromFormat('H:i', substr($start, 0, 5));
        $e = \Carbon\Carbon::createFromFormat('H:i', substr($end, 0, 5));
        if ($e->lessThanOrEqualTo($s)) {
            $e->addDay();
        }
        return rtrim(rtrim(number_format($s->diffInMinutes($e) / 60, 2), '0'), '.');
    };
@endphp
@if ($logoDataUri)
<x-pdf.contractHeader>
    <img
        src="{{ $logoDataUri }}"
        alt="Band Logo"
        class="max-w-[200px] max-h-[100px] mx-auto" />
</x-pdf.contractHeader>
@endif
<x-pdf.section>
    <h1 class="text-2xl font-bold mb-4 text-center">{{ $amendment->title() }} to Performance Agreement</h1>
    <p class="mb-3">
        This Amendment modifies the performance agreement for <strong>{{ $booking->name }}</strong>
        between <strong>{{ $booking->band->name }}</strong> ("Artist") and <strong>{{ $buyerName }}</strong> ("Buyer")@if ($signedOn), signed {{ $signedOn }}@endif
        (the "Agreement").
    </p>
    <p class="mb-3">
        Artist and Buyer agree to the changes below. Every other term of the Agreement, including any earlier
        amendments, stays in full force and effect.
    </p>
</x-pdf.section>

@if (count($eventChanges))
<x-pdf.section>
    <x-pdf.contractSectionHeader>
        Performance times
    </x-pdf.contractSectionHeader>
    <ul class="list-disc pl-5 my-3">
        @foreach ($eventChanges as $change)
            @php
                // An unchanged side keeps its current value on both sides of the comparison.
                $currentEvent = $booking->events->firstWhere('id', $change['id']);
                $keptStart = $currentEvent?->start_time?->format('H:i');
                $keptEnd = $currentEvent?->end_time?->format('H:i');
                $fromStart = $change['start_time']['from'] ?? $keptStart;
                $fromEnd = $change['end_time']['from'] ?? $keptEnd;
                $toStart = $change['start_time']['to'] ?? $keptStart;
                $toEnd = $change['end_time']['to'] ?? $keptEnd;
                $fromHours = $hours($fromStart, $fromEnd);
                $toHours = $hours($toStart, $toEnd);
            @endphp
            <li class="mb-2">
                <strong>
                    {{ !empty($change['date']) ? \Carbon\Carbon::parse($change['date'])->format('l, F j, Y') : '' }}
                    @if (!empty($change['title'])) — {{ $change['title'] }} @endif
                </strong>
                <br />
                Performance time changes from
                <strong>{{ $fmtTime($fromStart) }} – {{ $fmtTime($fromEnd) }}</strong>
                to
                <strong>{{ $fmtTime($toStart) }} – {{ $fmtTime($toEnd) }}</strong>@if ($fromHours && $toHours && $fromHours !== $toHours)
                    ({{ $fromHours }} hours → {{ $toHours }} hours)@endif.
            </li>
        @endforeach
    </ul>
</x-pdf.section>
@endif

@if ($priceChange)
<x-pdf.section>
    <x-pdf.contractSectionHeader>
        Compensation
    </x-pdf.contractSectionHeader>
    <div class="my-3">
        <p class="mb-3">
            Total compensation changes from
            <strong>${{ number_format((float) $priceChange['from'], 2) }}</strong>
            to <strong>${{ number_format((float) $priceChange['to'], 2) }}</strong>
            @php $delta = (float) $priceChange['to'] - (float) $priceChange['from']; @endphp
            ({{ $delta >= 0 ? 'an increase' : 'a decrease' }} of ${{ number_format(abs($delta), 2) }}).
        </p>
        <p class="mb-3">
            The deposit of <strong>${{ number_format((float) ($amendment->changeset['deposit'] ?? $booking->expected_deposit_amount), 2) }}</strong> is unchanged.
            Payments Buyer has already made count toward the new total, and the remaining balance is due on the
            schedule set out in the Agreement.
        </p>
    </div>
</x-pdf.section>
@endif

@if (filled($amendment->note))
<x-pdf.section>
    <x-pdf.contractSectionHeader>
        Additional terms
    </x-pdf.contractSectionHeader>
    <div class="my-3" style="white-space: pre-line;">{{ $amendment->note }}</div>
</x-pdf.section>
@endif

<x-pdf.section>
    <div class="mt-8">
        <p class="font-bold">
            Buyer
        </p>
        <p>I agree to this amendment to the Agreement</p>
        @foreach ($signatureBlocks as $blockSigner)
            <div class="{{ $loop->first ? '' : 'mt-8' }}" style="page-break-inside: avoid;">
                <div>
                    <strong class="underline">{{ $hasBuyerOverride ? $buyerName : ($blockSigner?->name ?? $buyerName) }}</strong> - <strong>{{ date('m/d/Y') }}</strong>
                </div>
                @if ($hasBuyerOverride && $blockSigner)
                    <div>
                        By: <strong>{{ $blockSigner->name }}</strong>, on behalf of {{ $buyerName }}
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
