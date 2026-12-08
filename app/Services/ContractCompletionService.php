<?php

namespace App\Services;

use App\Exceptions\SignedContractNotReadyException;
use App\Models\Bookings;
use App\Models\ContractAmendment;
use App\Models\Contracts;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ContractCompletionService
{
    public function markCompleted(Contracts $contract): void
    {
        if ($contract->status === 'completed')
        {
            return;
        }

        $contract->asset_url = $this->storeSignedPdf(
            $contract->envelope_id,
            $contract->contractable->band->site_name . '/' . $contract->contractable->name . '_signed_contract_' . time() . '.pdf',
        );
        $contract->save();

        $contract->status = 'completed';
        $contract->save();

        if ($contract->contractable_type === Bookings::class) {
            $contract->contractable->status = 'confirmed';
            $contract->contractable->save();

            $portalService = new ContactPortalService();
            try {
                $portalService->grantPortalAccessAfterContractCompletion($contract->contractable);
            } catch (\Exception $e) {
                Log::error('Failed to grant portal access after contract completion', [
                    'booking_id' => $contract->contractable->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Store the signed amendment and apply its changes to the booking. The
     * changes and the `completed` status are written together, so a retry
     * after a failure can't apply them twice.
     *
     * @throws SignedContractNotReadyException as for {@see markCompleted()}
     */
    public function markAmendmentCompleted(ContractAmendment $amendment): void
    {
        if ($amendment->status !== ContractAmendment::STATUS_SENT)
        {
            return;
        }

        $booking = $amendment->booking;
        $assetUrl = $this->storeSignedPdf(
            $amendment->envelope_id,
            $booking->band->site_name . '/' . $booking->name . '_signed_amendment_' . $amendment->number . '_' . time() . '.pdf',
        );

        DB::transaction(function () use ($amendment, $assetUrl)
        {
            $amendment = ContractAmendment::whereKey($amendment->id)->lockForUpdate()->firstOrFail();

            if ($amendment->status !== ContractAmendment::STATUS_SENT)
            {
                return;
            }

            app(SignedContractAmendmentService::class)->apply($amendment);

            $amendment->update([
                'asset_url' => $assetUrl,
                'status'    => ContractAmendment::STATUS_COMPLETED,
            ]);
        });

        // A note-only amendment changes no booking field, so nothing else
        // would tell open pages and apps that its status moved to signed.
        $booking->broadcastRefresh();
    }

    /**
     * Download the signed PDF from PandaDoc and store it on S3.
     *
     * @throws SignedContractNotReadyException when PandaDoc has not finished
     *         producing the signed document yet. The `recipient_completed`
     *         webhook fires before the document reaches `document.completed`
     *         and before the final PDF is rendered, so the caller must retry.
     *
     * @return string the stored path, as kept in `asset_url`
     */
    private function storeSignedPdf(string $envelopeId, string $path): string
    {
        $this->assertDocumentCompleted($envelopeId);

        $response = $this->pandaDoc()
            ->get('https://api.pandadoc.com/public/v1/documents/' . $envelopeId . '/download');

        if ($response->status() === 202 || $response->status() === 409) {
            throw new SignedContractNotReadyException(
                "PandaDoc has not finished generating the signed PDF for envelope {$envelopeId} (HTTP {$response->status()})",
                $this->retryAfterSeconds($response),
            );
        }

        $response->throw();

        if ($response->body() === '') {
            throw new SignedContractNotReadyException(
                "PandaDoc returned an empty PDF for envelope {$envelopeId}",
            );
        }

        Storage::disk('s3')->put(
            $path,
            $response->body(),
            ['visibility' => 'public']
        );

        return '/' . ltrim($path, '/');
    }

    private function assertDocumentCompleted(string $envelopeId): void
    {
        $response = $this->pandaDoc()
            ->acceptJson()
            ->get('https://api.pandadoc.com/public/v1/documents/' . $envelopeId);

        $response->throw();

        $status = $response->json('status');

        if ($status !== 'document.completed') {
            throw new SignedContractNotReadyException(
                "PandaDoc envelope {$envelopeId} is not completed yet (status: " . ($status ?? 'unknown') . ")",
            );
        }
    }

    private function pandaDoc(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withHeaders([
            'Authorization' => 'API-Key ' . config('services.pandadoc.api_key'),
        ]);
    }

    private function retryAfterSeconds(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        return is_numeric($header) ? max(0, (int) $header) : null;
    }
}
