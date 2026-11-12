<?php

use App\Http\Controllers\Api\V1\PaymentGatewaysController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:payment_gateways,read')->group(function (): void {
    Route::get('payment_gateways/drivers', [PaymentGatewaysController::class, 'drivers']);
    Route::get('payment_gateways', [PaymentGatewaysController::class, 'index']);
    Route::get('payment_gateways/{paymentGateway}', [PaymentGatewaysController::class, 'show']);
});

Route::middleware('billing.scope:payment_gateways,write')->group(function (): void {
    Route::post('payment_gateways', [PaymentGatewaysController::class, 'store']);
    Route::post('payment_gateways/{paymentGateway}', [PaymentGatewaysController::class, 'update']);
    Route::post('payment_gateways/{paymentGateway}/register_webhook', [PaymentGatewaysController::class, 'registerWebhook']);
    Route::delete('payment_gateways/{paymentGateway}', [PaymentGatewaysController::class, 'destroy']);
});
