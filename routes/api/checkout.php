<?php

use App\Http\Controllers\Api\V1\CheckoutSessionsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:checkout_sessions,read')->group(function (): void {
    Route::get('checkout/sessions', [CheckoutSessionsController::class, 'index']);
    Route::get('checkout/sessions/{session}', [CheckoutSessionsController::class, 'show']);
    Route::get('checkout/sessions/{session}/line_items', [CheckoutSessionsController::class, 'lineItems']);
});

Route::middleware('billing.scope:checkout_sessions,write')->group(function (): void {
    Route::post('checkout/sessions', [CheckoutSessionsController::class, 'store']);
    Route::post('checkout/sessions/{session}/expire', [CheckoutSessionsController::class, 'expire']);
});
