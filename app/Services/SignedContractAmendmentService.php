<?php

namespace App\Services;

use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\ContractAmendment;
use App\Models\Events;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Amendments to a contract the client has already signed.
 *
 * A signed PandaDoc document can't be edited or voided, so a change agreed
 * after signing (e.g. "play 30 minutes longer for $500 more") goes out as a
 * short addendum that the client signs on its own. Nothing on the booking
 * changes until every signer has signed it; then {@see apply()} writes the
 * agreed price and times to the booking and its events.
 *
 * (Recalling a contract that is still out for signature is a different
 * flow: {@see ContractAmendmentService}.)
 */
class SignedContractAmendmentService
{
    /**
     * Draw up an amendment, render its PDF and send it for signature.
     *
     * @param  array{price?: float|int|string|null, events?: array<int, array{id: int, start_time?: ?string, end_time?: ?string}>, note?: ?string}  $data
     * @param  Collection<int, Contacts>  $signers
     * @param  Collection<int, Contacts>|null  $ccRecipients
     *
     * @throws InvalidArgumentException when the booking can't be amended or nothing would change
     */
    public function send(Bookings $booking, array $data, Collection $signers, ?Collection $ccRecipients, ?User $author): ContractAmendment
    {
        $this->assertAmendable($booking);

        if ($signers->isEmpty())
        {
            throw new InvalidArgumentException('At least one signer is required.');
        }

        $changeset = $this->buildChangeset($booking, $data);
        $note = trim((string) ($data['note'] ?? '')) ?: null;

        if ($changeset['price'] === null && empty($changeset['events']) && $note === null)
        {
            throw new InvalidArgumentException('The amendment doesn\'t change anything. Change a time or the price, or add a note.');
        }

        $amendment = DB::transaction(function () use ($booking, $changeset, $note, $author)
        {
            $number = (int) ContractAmendment::where('booking_id', $booking->id)->lockForUpdate()->max('number') + 1;

            return ContractAmendment::create([
                'booking_id'  => $booking->id,
                'contract_id' => $booking->contract->id,
                'number'      => $number,
                'status'      => ContractAmendment::STATUS_DRAFT,
                'changeset'   => $changeset,
                'note'        => $note,
                'author_id'   => $author?->id,
            ]);
        });

        try
        {
            $this->storePdf($amendment, $this->renderPdf($amendment, $signers));
            $amendment->sendToPandaDoc($signers, $ccRecipients);
        }
        catch (\Throwable $e)
        {
            // Nobody has been asked to sign anything: drop the draft so the
            // band can fix the problem and try again under the same number.
            if ($amendment->envelope_id)
            {
                try
                {
                    $amendment->voidPandaDocDocument();
                }
                catch (\Throwable $voidError)
                {
                    Log::warning('Could not void PandaDoc draft of an unsent contract amendment', [
                        'amendment_id' => $amendment->id,
                        'envelope_id'  => $amendment->envelope_id,
                        'error'        => $voidError->getMessage(),
                    ]);
                }
            }
            if ($amendment->asset_url)
            {
                Storage::disk('s3')->delete($amendment->getFilePath());
            }
            $amendment->delete();

            throw $e;
        }

        // Other open pages and apps refetch the booking and its amendments.
        $booking->broadcastRefresh();

        return $amendment->fresh();
    }

    /**
     * Withdraw an amendment that hasn't been signed yet.
     *
     * @throws InvalidArgumentException when it is already signed or cancelled
     * @throws \App\Exceptions\PandaDocVoidException when PandaDoc refuses the void
     */
    public function cancel(ContractAmendment $amendment): void
    {
        if (!$amendment->isOpen())
        {
            throw new InvalidArgumentException('Only an amendment that hasn\'t been signed can be cancelled.');
        }

        $amendment->voidPandaDocDocument();
        $amendment->update(['status' => ContractAmendment::STATUS_CANCELLED]);
        $amendment->booking?->broadcastRefresh();
    }

    /**
     * Write the amendment's agreed values to the booking. Called once, when
     * the signed amendment comes back; the caller marks it completed in the
     * same transaction.
     */
    public function apply(ContractAmendment $amendment): void
    {
        $booking = Bookings::whereKey($amendment->booking_id)->lockForUpdate()->firstOrFail();
        $events = $booking->events()->get()->keyBy('id');
        $changedEventIds = [];

        foreach ($amendment->changeset['events'] ?? [] as $change)
        {
            /** @var Events|null $event */
            $event = $events->get($change['id'] ?? null);

            if (!$event)
            {
                Log::warning('Signed contract amendment refers to an event that no longer exists', [
                    'amendment_id' => $amendment->id,
                    'event_id'     => $change['id'] ?? null,
                ]);
                continue;
            }

            $attributes = [];
            foreach (['start_time', 'end_time'] as $field)
            {
                if (!empty($change[$field]))
                {
                    $attributes[$field] = $change[$field]['to'];
                }
            }

            if ($attributes)
            {
                $event->update($attributes);
                $changedEventIds[] = $event->id;
            }
        }

        if (!empty($amendment->changeset['price']))
        {
            $oldPrice = (float) $booking->price;
            $newPrice = (float) $amendment->changeset['price']['to'];

            // The signed contract fixed the deposit as a dollar amount. A
            // percentage deposit would silently grow with the new price, so
            // pin it to what was agreed.
            if ($booking->deposit_type === 'percent')
            {
                $booking->deposit_value = (float) $booking->expected_deposit_amount;
                $booking->deposit_type = 'amount';
            }

            $booking->price = $newPrice;
            $booking->save();

            $this->distributePriceChange($events, $newPrice - $oldPrice, $changedEventIds);
        }
    }

    private function assertAmendable(Bookings $booking): void
    {
        $contract = $booking->contract;

        if (!$contract || $contract->status !== 'completed')
        {
            throw new InvalidArgumentException('Only a signed contract can be amended this way.');
        }

        if ($booking->status === 'cancelled')
        {
            throw new InvalidArgumentException('A cancelled booking can\'t be amended.');
        }

        $open = $booking->contractAmendments()
            ->whereIn('status', [ContractAmendment::STATUS_DRAFT, ContractAmendment::STATUS_SENT])
            ->exists();

        if ($open)
        {
            throw new InvalidArgumentException('An amendment is already out for signature. Cancel it before sending another.');
        }
    }

    /**
     * Compare the requested values with the booking as it stands and keep
     * only what actually changes.
     */
    private function buildChangeset(Bookings $booking, array $data): array
    {
        $events = $booking->events()->get()->keyBy('id');
        $eventChanges = [];

        foreach ($data['events'] ?? [] as $requested)
        {
            /** @var Events|null $event */
            $event = $events->get((int) ($requested['id'] ?? 0));

            if (!$event)
            {
                throw new InvalidArgumentException('One of the events isn\'t part of this booking.');
            }

            $change = [
                'id'         => $event->id,
                'title'      => $event->title,
                'date'       => $event->date?->format('Y-m-d'),
                'start_time' => $this->timeChange($event->start_time?->format('H:i'), $requested['start_time'] ?? null),
                'end_time'   => $this->timeChange($event->end_time?->format('H:i'), $requested['end_time'] ?? null),
            ];

            if ($change['start_time'] || $change['end_time'])
            {
                $eventChanges[] = $change;
            }
        }

        $price = null;
        if (isset($data['price']) && $data['price'] !== '')
        {
            $from = number_format((float) $booking->price, 2, '.', '');
            $to = number_format((float) $data['price'], 2, '.', '');
            if ($from !== $to)
            {
                $price = ['from' => $from, 'to' => $to];
            }
        }

        return ['price' => $price, 'events' => $eventChanges];
    }

    private function timeChange(?string $from, ?string $to): ?array
    {
        if ($to === null || $to === '' || $to === $from)
        {
            return null;
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * Spread a price change over event values without disturbing a custom
     * split: the difference goes to the events whose times changed (or to
     * every event when only the price did).
     *
     * @param  Collection<int, Events>  $events
     * @param  array<int, int>  $changedEventIds
     */
    private function distributePriceChange(Collection $events, float $delta, array $changedEventIds): void
    {
        if ($events->isEmpty() || abs($delta) < 0.005)
        {
            return;
        }

        $targets = $changedEventIds
            ? $events->only($changedEventIds)
            : $events;

        $share = round($delta / $targets->count(), 2);
        $remainder = round($delta - $share * $targets->count(), 2);

        foreach ($targets->values() as $index => $event)
        {
            $amount = $share + ($index === 0 ? $remainder : 0);
            $event->update(['value' => max(0, (float) $event->value + $amount)]);
        }
    }

    /**
     * @param  Collection<int, Contacts>  $signers
     */
    private function renderPdf(ContractAmendment $amendment, Collection $signers): string
    {
        $booking = $amendment->booking()->with(['band', 'events', 'contract'])->firstOrFail();

        $html = view('pdf.contractAmendment', [
            'amendment'   => $amendment,
            'booking'     => $booking,
            'signers'     => $signers->values(),
            'logoDataUri' => $booking->band->logo ? $booking->bandLogoDataUri() : null,
        ])->render();

        return app(PdfGeneratorService::class)->generateFromHtml($html, 'Legal', true);
    }

    private function storePdf(ContractAmendment $amendment, string $pdf): void
    {
        $booking = $amendment->booking;
        $path = $booking->band->site_name . '/contracts/' . $booking->name
            . '_amendment_' . $amendment->number . '_' . time() . '.pdf';

        Storage::disk('s3')->put($path, $pdf, ['visibility' => 'public']);

        $amendment->update(['asset_url' => '/' . ltrim($path, '/')]);
    }
}
