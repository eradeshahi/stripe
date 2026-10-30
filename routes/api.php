<?php

use App\Http\Middleware\ApplyTestClock;
use Illuminate\Support\Facades\Route;

Route::middleware(['billing.auth', 'billing.ratelimit', 'billing.idempotency', ApplyTestClock::class])->group(function (): void {
    foreach (glob(__DIR__.'/api/*.php') as $file) {
        require $file;
    }
});
