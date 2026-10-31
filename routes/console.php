<?php

use App\Billing\Services\BillingEngine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('billing:advance', function (BillingEngine $engine) {
    $engine->run();
    $this->info('Billing advanced to '.now()->toIso8601String());
})->purpose('Roll subscription periods, issue renewal invoices, retry payments and run dunning');

// A short mutex expiry: a killed run must not block billing for the 24-hour default (the engine itself is row-locked).
Schedule::command('billing:advance')->everyMinute()->withoutOverlapping(10);
Schedule::command('billing:prune')->hourly();
Schedule::command('billing:webhooks:dispatch-due')->everyMinute()->withoutOverlapping(10);
Schedule::command('billing:webhooks:prune')->daily();
Schedule::command('billing:checkout:expire')->everyMinute()->withoutOverlapping(10);
