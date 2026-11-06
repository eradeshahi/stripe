<?php

use App\Http\Controllers\Webhooks\GatewayWebhookController;
use App\Http\Controllers\Webhooks\PaymentCallbackController;
use Illuminate\Support\Facades\Route;

// Unauthenticated inbound callbacks (payment providers). PaymentService::handleWebhook authenticates each one
// (IP allowlist, HMAC over timestamp + raw body, replay ledger) before touching any data.
Route::post('payments/{provider}', PaymentCallbackController::class)
    ->middleware('throttle:600,1')
    ->name('webhooks.payments');

// A merchant connection's webhook: its driver authenticates it with that connection's credentials.
Route::post('gateways/{gateway}', GatewayWebhookController::class)
    ->middleware('throttle:600,1,gateway-webhooks')
    ->name('webhooks.gateways');
