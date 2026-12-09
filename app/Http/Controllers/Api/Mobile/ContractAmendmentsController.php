<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Exceptions\PandaDocVoidException;
use App\Http\Controllers\ContractAmendmentsController as WebContractAmendmentsController;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreContractAmendmentRequest;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\ContractAmendment;
use App\Services\SignedContractAmendmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/**
 * Mobile: amend a contract the client has already signed.
 */
class ContractAmendmentsController extends Controller
{
    public function index(Bands $band, Bookings $booking): JsonResponse
    {
        return response()->json([
            'amendments' => $this->list($booking),
        ]);
    }

    public function store(
        StoreContractAmendmentRequest $request,
        Bands $band,
        Bookings $booking,
        SignedContractAmendmentService $service,
    ): JsonResponse {
        try
        {
            $amendment = $service->send(
                $booking,
                $request->amendmentData(),
                $request->signerContacts(),
                $request->ccContacts(),
                $request->user(),
            );
        }
        catch (InvalidArgumentException $e)
        {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        catch (\Throwable $e)
        {
            report($e);
            return response()->json(['message' => 'The amendment couldn\'t be sent. Please try again.'], 500);
        }

        return response()->json([
            'amendment'  => $amendment->load('author')->toSummaryArray(),
            'amendments' => $this->list($booking),
        ], 201);
    }

    public function cancel(
        Bands $band,
        Bookings $booking,
        ContractAmendment $contractAmendment,
        SignedContractAmendmentService $service,
    ): JsonResponse {
        try
        {
            $service->cancel($contractAmendment);
        }
        catch (InvalidArgumentException $e)
        {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        catch (PandaDocVoidException $e)
        {
            report($e);
            return response()->json([
                'message' => 'PandaDoc wouldn\'t recall this amendment. Please try again, or void it from the PandaDoc dashboard.',
            ], 502);
        }

        return response()->json([
            'amendments' => $this->list($booking),
        ]);
    }

    public function viewUrl(Bands $band, Bookings $booking, ContractAmendment $contractAmendment): JsonResponse
    {
        abort_unless(filled($contractAmendment->asset_url), 404, 'Amendment file not found');

        $expiresAt = now()->addMinutes(15);
        $url = URL::temporarySignedRoute(
            'mobile.bookings.contract.amendments.view.signed',
            $expiresAt,
            ['band' => $band->id, 'booking' => $booking->id, 'contractAmendment' => $contractAmendment->id],
        );

        return response()->json([
            'url'        => $url,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    /**
     * Public route: the signed URL is the authorisation.
     */
    public function viewSigned(Bands $band, Bookings $booking, ContractAmendment $contractAmendment)
    {
        abort_unless(request()->hasValidSignature(), 403);
        abort_unless($booking->band_id === $band->id && $contractAmendment->booking_id === $booking->id, 404);

        return WebContractAmendmentsController::streamPdf($contractAmendment);
    }

    private function list(Bookings $booking): array
    {
        return $booking->contractAmendments()
            ->with('author')
            ->get()
            ->map(fn (ContractAmendment $a) => $a->toSummaryArray())
            ->values()
            ->all();
    }
}
