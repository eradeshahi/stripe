<?php

use App\Billing\Services\BillingEngine;
use App\Billing\Support\HealthCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('billing:advance {--shard= : Only shard K of N (e.g. 1/4); run every shard to cover all work}', function (BillingEngine $engine, HealthCheck $health) {
    $shard = null;

    if (($spec = $this->option('shard')) !== null) {
        if (! preg_match('/^(\d+)\/(\d+)$/', (string) $spec, $m) || (int) $m[2] < 1 || (int) $m[1] >= (int) $m[2]) {
            $this->error('--shard must be K/N with 0 <= K < N, for example 0/4.');

            return 1;
        }

        $shard = [(int) $m[1], (int) $m[2]];
    }

    $started = hrtime(true);
    $engine->run($shard);
    $health->recordEngineRun();
    Log::info('billing:advance finished', ['duration_ms' => intdiv(hrtime(true) - $started, 1_000_000)]);
    $this->info('Billing advanced to '.now()->toIso8601String());
})->purpose('Roll subscription periods, issue renewal invoices, retry payments and run dunning');

// Short mutex expiries: a killed run must not block billing for the 24-hour default (the engine itself is row-locked).
// onOneServer needs a cache store shared by every server (database or redis).
// BILLING_ENGINE_SHARDS > 1 splits a pass over parallel processes (a 20k-renewal pass is commit-latency bound).
$engineShards = max(1, (int) config('billing.engine_shards', 1));

if ($engineShards === 1) {
    Schedule::command('billing:advance')->everyMinute()->withoutOverlapping(10)->onOneServer();
} else {
    foreach (range(0, $engineShards - 1) as $index) {
        Schedule::command('billing:advance', ['--shard' => "{$index}/{$engineShards}"])->everyMinute()->runInBackground()->withoutOverlapping(10)->onOneServer();
    }
}
Schedule::command('billing:metrics:refresh')->everyTenMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('billing:prune')->hourly()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:sandbox:reset')->hourly()->runInBackground()->withoutOverlapping(120)->onOneServer();
Schedule::command('billing:webhooks:dispatch-due')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('billing:webhooks:prune')->daily()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:checkout:expire')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('billing:usage:reconcile')->hourly()->runInBackground()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:payments:reconcile')->everyTenMinutes()->withoutOverlapping(30)->onOneServer();
Schedule::command('queue:prune-failed', ['--hours' => 168])->daily()->withoutOverlapping(60)->onOneServer();
Schedule::command('billing:sync-entitlements')->daily()->withoutOverlapping(120)->onOneServer();
Schedule::command('billing:emails:expiring-cards')->dailyAt('09:00')->withoutOverlapping(120)->onOneServer();
