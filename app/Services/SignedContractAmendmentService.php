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
    /** A draft older than this was abandoned by a request that died mid-send. */
    public const STALE_DRAFT_MINUTES = 10;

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
        $this->assertContractSigned($booking);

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
            // Lock the booking so two requests can't both pass the
            // one-open-amendment check and send successive amendments.
            $locked = Bookings::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if ($this->hasOpenAmendment($locked))
            {
                throw new InvalidArgumentException('An amendment is already out for signature. Cancel it before sending another.');
            }

            // The deposit the amendment promises stays fixed at what it was
            // when it was drawn up, even if the booking is edited meanwhile.
            if ($changeset['price'] !== null)
            {
                $changeset['deposit'] = number_format((float) $locked->expected_deposit_amount, 2, '.', '');
            }

            $number = (int) ContractAmendment::where('booking_id', $locked->id)->max('number') + 1;

            return ContractAmendment::create([
                'booking_id'  => $locked->id,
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
            $this->abandonUnsent($amendment);

            throw $e;
        }

        // Other open pages and apps refetch the booking and its amendments.
        $booking->broadcastRefresh();

        return $amendment->fresh();
    }

    /**
     * Clean up after a failed send. Without a PandaDoc document nobody can
     * have been asked to sign, so the draft is dropped and the band can
     * retry under the same number. Once PandaDoc has a document the send may
     * have reached the client even though we saw an error, so the amendment
     * is kept: cancelled when PandaDoc confirms the void, otherwise left out
     * for signature so a signature still completes it and the band can
     * cancel it later.
     */
    private function abandonUnsent(ContractAmendment $amendment): void
    {
        if (!$amendment->envelope_id)
        {
            if ($amendment->asset_url)
            {
                Storage::disk('s3')->delete($amendment->getFilePath());
            }
            $amendment->delete();

            return;
        }

        try
        {
            $amendment->voidPandaDocDocument();
            $amendment->update(['status' => ContractAmendment::STATUS_CANCELLED]);
        }
        catch (\Throwable $voidError)
        {
            $amendment->update(['status' => ContractAmendment::STATUS_SENT]);

            Log::warning('Contract amendment send failed and PandaDoc could not void it; left out for signature', [
                'amendment_id' => $amendment->id,
                'envelope_id'  => $amendment->envelope_id,
                'error'        => $voidError->getMessage(),
            ]);
        }

        $amendment->booking?->broadcastRefresh();
    }

    /**
     * Withdraw an amendment that hasn't been signed yet.
     *
     * @throws InvalidArgumentException when it is signed, cancelled or still being prepared
     * @throws \App\Exceptions\PandaDocVoidException when PandaDoc refuses the void
     */
    public function cancel(ContractAmendment $amendment): void
    {
        if (!$amendment->isOpen())
        {
            throw new InvalidArgumentException('Only an amendment that hasn\'t been signed can be cancelled.');
        }

        // A draft is still being rendered and sent by another request, which
        // would go on to send it after we "cancelled" it. Only a draft that
        // has been stuck for a while (its request died) can be cancelled.
        if ($amendment->status === ContractAmendment::STATUS_DRAFT
            && $amendment->created_at?->gt(now()->subMinutes(self::STALE_DRAFT_MINUTES)))
        {
            throw new InvalidArgumentException('This amendment is still being prepared. Try again in a moment.');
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

            // The amendment promised the deposit as a dollar amount. A
            // percentage deposit would silently grow with the new price, so
            // pin it to the amount in the signed amendment.
            $agreedDeposit = $amendment->changeset['deposit'] ?? null;
            if ($agreedDeposit !== null)
            {
                $booking->deposit_type = 'amount';
                $booking->deposit_value = (float) $agreedDeposit;
            }
            elseif ($booking->deposit_type === 'percent')
            {
                $booking->deposit_value = (float) $booking->expected_deposit_amount;
                $booking->deposit_type = 'amount';
            }

            $booking->price = $newPrice;
            $booking->save();

            $this->distributePriceChange($events, $newPrice - $oldPrice, $changedEventIds);

            // Member payouts are computed from the payout's base amount, which
            // follows the event values (as BookingsController does on a price edit).
            if ($booking->payout)
            {
                $booking->payout->update(['base_amount' => $booking->fresh()->total_event_value]);
                $booking->payout->recalculateAdjustedAmount();
            }
        }
    }

    private function assertContractSigned(Bookings $booking): void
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
    }

    private function hasOpenAmendment(Bookings $booking): bool
    {
        return $booking->contractAmendments()
            ->whereIn('status', [ContractAmendment::STATUS_DRAFT, ContractAmendment::STATUS_SENT])
            ->exists();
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
     * every event when only the price did). No event drops below $0; any
     * part of a reduction those events can't absorb comes off the booking's
     * other events, so the values still add up to the signed price.
     *
     * @param  Collection<int, Events>  $events
     * @param  array<int, int>  $changedEventIds
     */
    private function distributePriceChange(Collection $events, float $delta, array $changedEventIds): void
    {
        $deltaCents = (int) round($delta * 100);

        if ($events->isEmpty() || $deltaCents === 0)
        {
            return;
        }

        // Plain id lists: Eloquent's only()/except() re-index the collection.
        $allIds = $events->keys()->all();
        $targetIds = $changedEventIds ? array_values(array_intersect($allIds, $changedEventIds)) : $allIds;
        $otherIds = array_values(array_diff($allIds, $targetIds));

        /** @var array<int, int> $cents event id => value in cents */
        $cents = $events->mapWithKeys(fn (Events $e) => [$e->id => (int) round((float) $e->value * 100)])->all();

        $remaining = $this->spread($cents, $targetIds, $deltaCents);
        if ($remaining !== 0)
        {
            $remaining = $this->spread($cents, $otherIds, $remaining);
        }

        if ($remaining !== 0)
        {
            Log::warning('Event values could not absorb the whole amended price change', [
                'booking_id'    => $events->first()->eventable_id,
                'unabsorbed'    => $remaining / 100,
            ]);
        }

        foreach ($events as $id => $event)
        {
            if ((int) round((float) $event->value * 100) !== $cents[$id])
            {
                $event->update(['value' => $cents[$id] / 100]);
            }
        }
    }

    /**
     * Add $deltaCents across $ids as evenly as possible, never taking an
     * event below zero. Returns what couldn't be placed.
     *
     * @param  array<int, int>  $cents
     * @param  array<int, int>  $ids
     */
    private function spread(array &$cents, array $ids, int $deltaCents): int
    {
        if ($deltaCents > 0)
        {
            if (!$ids)
            {
                return $deltaCents;
            }
            $share = intdiv($deltaCents, count($ids));
            $extra = $deltaCents - $share * count($ids);
            foreach (array_values($ids) as $i => $id)
            {
                $cents[$id] += $share + ($i < $extra ? 1 : 0);
            }

            return 0;
        }

        $toTake = -$deltaCents;
        while ($toTake > 0)
        {
            $open = array_values(array_filter($ids, fn ($id) => $cents[$id] > 0));
            if (!$open)
            {
                break;
            }
            $share = max(1, intdiv($toTake, count($open)));
            foreach ($open as $id)
            {
                $take = min($share, $cents[$id], $toTake);
                $cents[$id] -= $take;
                $toTake -= $take;
                if ($toTake === 0)
                {
                    break;
                }
            }
        }

        return -$toTake;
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
