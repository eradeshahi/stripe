<?php

use Illuminate\Support\Facades\Route;

Route::middleware(['billing.auth', 'billing.ratelimit', 'billing.idempotency'])->group(function (): void {
    foreach (glob(__DIR__.'/api/*.php') as $file) {
        require $file;
    }
});
