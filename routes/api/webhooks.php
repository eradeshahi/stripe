<?php

use App\Http\Controllers\Api\V1\EventsController;
use App\Http\Controllers\Api\V1\WebhookDeliveriesController;
use App\Http\Controllers\Api\V1\WebhookEndpointsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:events,read')->group(function (): void {
    Route::get('events', [EventsController::class, 'index']);
    Route::get('events/{event}', [EventsController::class, 'show']);
});

Route::middleware('billing.scope:webhook_endpoints,read')->group(function (): void {
    Route::get('webhook_endpoints', [WebhookEndpointsController::class, 'index']);
    Route::get('webhook_endpoints/{webhookEndpoint}', [WebhookEndpointsController::class, 'show']);
    Route::get('webhook_endpoints/{webhookEndpoint}/deliveries', [WebhookEndpointsController::class, 'deliveries']);
    Route::get('webhook_deliveries/{webhookDelivery}', [WebhookDeliveriesController::class, 'show']);
});

Route::middleware('billing.scope:webhook_endpoints,write')->group(function (): void {
    Route::post('webhook_endpoints', [WebhookEndpointsController::class, 'store']);
    Route::post('webhook_endpoints/{webhookEndpoint}', [WebhookEndpointsController::class, 'update']);
    Route::delete('webhook_endpoints/{webhookEndpoint}', [WebhookEndpointsController::class, 'destroy']);
    Route::post('webhook_endpoints/{webhookEndpoint}/rotate_secret', [WebhookEndpointsController::class, 'rotateSecret']);
    // Each of these sends a request to a merchant-chosen URL: capped so the platform cannot be used to flood one.
    Route::middleware('billing.limit:webhook_sends,30')->group(function (): void {
        Route::post('webhook_endpoints/{webhookEndpoint}/test', [WebhookEndpointsController::class, 'test']);
        Route::post('webhook_deliveries/{webhookDelivery}/resend', [WebhookDeliveriesController::class, 'resend']);
        Route::post('events/{event}/resend', [EventsController::class, 'resend']);
    });
});
