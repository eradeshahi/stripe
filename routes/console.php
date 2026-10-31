<?php

use App\Billing\Services\BillingEngine;
use App\Billing\Support\HealthCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('billing:advance', function (BillingEngine $engine, HealthCheck $health) {
    $started = hrtime(true);
    $engine->run();
    $health->recordEngineRun();
    Log::info('billing:advance finished', ['duration_ms' => intdiv(hrtime(true) - $started, 1_000_000)]);
    $this->info('Billing advanced to '.now()->toIso8601String());
})->purpose('Roll subscription periods, issue renewal invoices, retry payments and run dunning');

// Short mutex expiries: a killed run must not block billing for the 24-hour default (the engine itself is row-locked).
// onOneServer needs a cache store shared by every server (database or redis).
Schedule::command('billing:advance')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('billing:prune')->hourly()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:webhooks:dispatch-due')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('billing:webhooks:prune')->daily()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:checkout:expire')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('queue:prune-failed', ['--hours' => 168])->daily()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:sync-entitlements')->daily()->withoutOverlapping(120)->onOneServer();
