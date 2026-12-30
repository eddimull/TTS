<?php

namespace App\Providers;

use App\Models\Bookings;
use App\Models\QuestionnaireInstances;
use App\Models\QuestionnaireResponses;
use App\Models\Rehearsal;
use App\Observers\QuestionnaireClientNotesObserver;

use App\Observers\EventObserver;
use App\Observers\RehearsalObserver;
use App\Events\PaymentWasReceived;
use App\Observers\BookingObserver;

use Illuminate\Auth\Events\Registered;
use App\Listeners\SendPaymentNotification;
use App\Models\Events;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        PaymentWasReceived::class => [
            SendPaymentNotification::class,
        ],
        \Illuminate\Notifications\Events\NotificationSent::class => [
            \App\Listeners\BroadcastDatabaseNotification::class,
            \App\Listeners\PushDatabaseNotification::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        Bookings::observe(BookingObserver::class);
        Events::observe(EventObserver::class);
        Rehearsal::observe(RehearsalObserver::class);
        QuestionnaireInstances::observe(QuestionnaireClientNotesObserver::class);
        QuestionnaireResponses::observe(QuestionnaireClientNotesObserver::class);
    }
}
