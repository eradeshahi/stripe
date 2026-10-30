<?php

use App\Billing\Services\BillingEngine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('billing:advance', function (BillingEngine $engine) {
    $engine->run();
    $this->info('Billing advanced to '.now()->toIso8601String());
})->purpose('Roll subscription periods, issue renewal invoices, retry payments and run dunning');

Schedule::command('billing:advance')->everyMinute()->withoutOverlapping();
Schedule::command('billing:prune')->hourly();
Schedule::command('billing:webhooks:dispatch-due')->everyMinute()->withoutOverlapping();
Schedule::command('billing:webhooks:prune')->daily();
Schedule::command('billing:checkout:expire')->everyMinute()->withoutOverlapping();
