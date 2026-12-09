<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BookingsController;
use App\Http\Controllers\ContractsController;

Route::middleware(['auth', 'verified'])->group(function ()
{
    Route::get('bookings', [BookingsController::class, 'index'])->name('Bookings Home');
    Route::resource('bands.booking', BookingsController::class)
        ->parameters(['bands' => 'band', 'booking' => 'booking'])
        ->except(['index', 'edit'])
        ->middleware('booking.access')
        ->names([
            'show' => 'Booking Details',
        ]);

    Route::post('bands/{band}/booking/{booking}', [BookingsController::class, 'cancelBooking'])
        ->name('Cancel Booking')
        ->middleware('booking.access');
    Route::get('bands/{band}/booking/create', [BookingsController::class, 'create'])
        ->name('Create Booking')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/downloadReceipt', [BookingsController::class, 'receipt'])
        ->name('Booking Receipt')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/events', [BookingsController::class, 'events'])
        ->name('Booking Events')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/media', [BookingsController::class, 'media'])
        ->name('Booking Media')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/contacts', [BookingsController::class, 'contacts'])
        ->name('Booking Contacts')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contacts', [BookingsController::class, 'storeContact'])
        ->name('Store Booking Contact')
        ->middleware('booking.access');

    Route::put('bands/{band}/booking/{booking}/contacts/{contact}', [BookingsController::class, 'updateContact'])
        ->name('Update Booking Contact')
        ->middleware('booking.access');

    Route::delete('bands/{band}/booking/{booking}/{contact}', [BookingsController::class, 'destroyContact'])
        ->name('Delete Booking Contact')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/finances', [BookingsController::class, 'finances'])
        ->name('Booking Finances')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/contract', [BookingsController::class, 'contract'])
        ->name('Booking Contract')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/contract/download', [BookingsController::class, 'downloadContract'])
        ->name('Download Booking Contract')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contract/upload', [BookingsController::class, 'uploadContract'])
        ->name('Upload Booking Contract')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/contract/view', [ContractsController::class, 'viewBookingContract'])
        ->name('View Booking Contract')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contract/save', [ContractsController::class, 'update'])
        ->name('Update Booking Contract')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contract/send', [ContractsController::class, 'sendBookingContract'])
        ->name('Send Booking Contract')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contract/amend', [ContractsController::class, 'amendBookingContract'])
        ->name('Amend Booking Contract')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contract/amendments', [\App\Http\Controllers\ContractAmendmentsController::class, 'store'])
        ->name('Store Contract Amendment')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contract/amendments/{contractAmendment}/cancel', [\App\Http\Controllers\ContractAmendmentsController::class, 'cancel'])
        ->name('Cancel Contract Amendment')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/contract/amendments/{contractAmendment}/view', [\App\Http\Controllers\ContractAmendmentsController::class, 'view'])
        ->name('View Contract Amendment')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/finances', [BookingsController::class, 'storePayment'])
        ->name('Store Booking Payment')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/finances/invoice', [BookingsController::class, 'storeInvoice'])
        ->name('Store Booking Invoice')
        ->middleware('booking.access');

    Route::delete('bands/{band}/booking/{booking}/finances/{payment}', [BookingsController::class, 'destroyPayment'])
        ->name('Delete Booking Payment')
        ->middleware('booking.access');

    Route::match(['post', 'put'], 'bands/{band}/booking/{booking}/events/{event?}', [BookingsController::class, 'updateOrCreateEvent'])
        ->name('Update Booking Event')
        ->middleware('booking.access');

    Route::delete('bands/{band}/booking/{booking}/events/{event}', [BookingsController::class, 'deleteEvent'])
        ->name('Delete Booking Event')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/lineup', [BookingsController::class, 'lineup'])
        ->name('Booking Lineup')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/payout', [BookingsController::class, 'payout'])
        ->name('Booking Payout')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/history', [BookingsController::class, 'history'])
        ->name('bookings.history')
        ->middleware('booking.access');

    Route::get('bands/{band}/booking/{booking}/history/json', [BookingsController::class, 'historyJson'])
        ->name('bookings.historyJson')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contacts/enable-portal', [BookingsController::class, 'enableContactPortalAccess'])
        ->name('booking.contact.enablePortal')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/contacts/disable-portal', [BookingsController::class, 'disableContactPortalAccess'])
        ->name('booking.contact.disablePortal')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/payout/adjustments', [BookingsController::class, 'storePayoutAdjustment'])
        ->name('booking.payout.storeAdjustment')
        ->middleware('booking.access');

    Route::delete('bands/{band}/booking/{booking}/payout/adjustments/{adjustment}', [BookingsController::class, 'destroyPayoutAdjustment'])
        ->name('booking.payout.destroyAdjustment')
        ->middleware('booking.access');

    Route::put('bands/{band}/booking/{booking}/payout/configuration', [BookingsController::class, 'updatePayoutConfiguration'])
        ->name('booking.payout.updateConfiguration')
        ->middleware('booking.access');

    Route::post('bands/{band}/booking/{booking}/questionnaires', [\App\Http\Controllers\BookingQuestionnaireController::class, 'send'])
        ->name('bookings.questionnaires.send');
    Route::post('bands/{band}/booking/{booking}/questionnaires/{instance}/resend', [\App\Http\Controllers\BookingQuestionnaireController::class, 'resend'])
        ->name('bookings.questionnaires.resend');
    Route::post('bands/{band}/booking/{booking}/questionnaires/{instance}/lock', [\App\Http\Controllers\BookingQuestionnaireController::class, 'lock'])
        ->name('bookings.questionnaires.lock');
    Route::post('bands/{band}/booking/{booking}/questionnaires/{instance}/unlock', [\App\Http\Controllers\BookingQuestionnaireController::class, 'unlock'])
        ->name('bookings.questionnaires.unlock');
    Route::delete('bands/{band}/booking/{booking}/questionnaires/{instance}', [\App\Http\Controllers\BookingQuestionnaireController::class, 'destroy'])
        ->name('bookings.questionnaires.destroy');
});
Route::get('{booking}/downloadReceiptPDF', [BookingsController::class, 'paymentPDF'])->name('bookingpaymentpdf');
