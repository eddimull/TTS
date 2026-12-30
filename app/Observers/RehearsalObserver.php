<?php

namespace App\Observers;

use App\Jobs\ProcessEventUpdated;
use App\Models\Rehearsal;

class RehearsalObserver
{
    /**
     * A rehearsal's Google Calendar entry belongs to its event, but the entry's
     * description (notes, venue, ...) comes from the rehearsal row, and saving
     * that row alone never fires EventObserver. The job is unique per event, so
     * saving both together still syncs once.
     */
    public function updated(Rehearsal $rehearsal): void
    {
        foreach ($rehearsal->events()->get() as $event) {
            // Same settle delay as EventObserver::updated().
            ProcessEventUpdated::dispatch($event, $event->getOriginal())->delay(now()->addSeconds(2));
        }
    }
}
