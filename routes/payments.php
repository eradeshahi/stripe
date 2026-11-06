<?php

use App\Http\Controllers\PaymentReturnController;
use Illuminate\Support\Facades\Route;

// The customer coming back from a gateway (GET, or the bank's cross-site POST: no session, no CSRF). The token is a
// single-purpose secret stored on the payment; the driver verifies the outcome server-to-server.
Route::match(['GET', 'POST'], '/pay/return/{token}', [PaymentReturnController::class, 'return'])
    ->middleware('throttle:60,1,payment-returns')
    ->name('payments.return');

// Auto-submitting form for gateways that need a POST redirect (Shaparak banks). Signed link, nothing secret in it.
Route::get('/pay/redirect/{payment}', [PaymentReturnController::class, 'redirect'])
    ->middleware(['signed', 'throttle:60,1,payment-redirects'])
    ->name('payments.redirect');
