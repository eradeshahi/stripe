<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\DiscountController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\WebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['auth:sanctum'])->group(static function (): void {
    Route::post('subscriptions', [SubscriptionController::class, 'store']);
    Route::get('subscriptions', [SubscriptionController::class, 'index']);
    Route::get('subscriptions/{subscription}', [SubscriptionController::class, 'show']);
    Route::patch('subscriptions/{subscription}', [SubscriptionController::class, 'update']);
    Route::post('subscriptions/{subscription}/pause', [SubscriptionController::class, 'pause']);
    Route::post('subscriptions/{subscription}/resume', [SubscriptionController::class, 'resume']);
    Route::post('subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel']);
    Route::post('subscriptions/{subscription}/usage', [SubscriptionController::class, 'recordUsage']);

    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::post('invoices/generate', [InvoiceController::class, 'generate']);
    Route::post('invoices/{invoice}/retry-webhook', [InvoiceController::class, 'retryWebhook']);

    Route::post('discounts/validate', [DiscountController::class, 'validateCode']);
});

Route::prefix('webhooks')->group(static function (): void {
    Route::post('payment', [WebhookController::class, 'payment']);
});

