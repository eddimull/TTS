<?php

namespace App\Http\Controllers;

use App\Exceptions\PandaDocVoidException;
use App\Http\Requests\StoreContractAmendmentRequest;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\ContractAmendment;
use App\Services\SignedContractAmendmentService;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Web: amend a contract the client has already signed.
 */
class ContractAmendmentsController extends Controller
{
    public function store(
        StoreContractAmendmentRequest $request,
        Bands $band,
        Bookings $booking,
        SignedContractAmendmentService $service,
    ) {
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
            return redirect()->back()->withErrors(['Cannot amend' => $e->getMessage()])->withInput();
        }
        catch (\Throwable $e)
        {
            report($e);
            return redirect()->back()
                ->withErrors(['Amendment failed' => 'The amendment couldn\'t be sent. Please try again.'])
                ->withInput();
        }

        return redirect()->back()->with('successMessage', $amendment->title() . ' was sent for signature.');
    }

    public function cancel(Bands $band, Bookings $booking, ContractAmendment $contractAmendment, SignedContractAmendmentService $service)
    {
        abort_unless($contractAmendment->booking_id === $booking->id, 404);
        // `booking.access` only checks band membership.
        abort_unless(request()->user()->canWrite('bookings', $booking->band_id), 403);

        try
        {
            $service->cancel($contractAmendment);
        }
        catch (InvalidArgumentException $e)
        {
            return redirect()->back()->withErrors(['Cannot cancel' => $e->getMessage()]);
        }
        catch (PandaDocVoidException $e)
        {
            report($e);
            return redirect()->back()->withErrors([
                'Cancel failed' => 'PandaDoc wouldn\'t recall this amendment. Please try again, or void it from the PandaDoc dashboard.',
            ]);
        }

        return redirect()->back()->with('successMessage', $contractAmendment->title() . ' was cancelled.');
    }

    public function view(Bands $band, Bookings $booking, ContractAmendment $contractAmendment)
    {
        abort_unless($contractAmendment->booking_id === $booking->id, 404);
        abort_unless(request()->user()->canRead('bookings', $booking->band_id), 403);

        return self::streamPdf($contractAmendment);
    }

    public static function streamPdf(ContractAmendment $amendment, string $disposition = 'inline')
    {
        $path = $amendment->getFilePath();

        if ($path === '' || !Storage::disk('s3')->exists($path))
        {
            abort(404, 'Amendment file not found');
        }

        $stream = Storage::disk('s3')->readStream($path);

        return response()->stream(
            function () use ($stream) { fpassthru($stream); },
            200,
            [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => $disposition . '; filename="' . basename($path) . '"',
            ]
        );
    }
}
