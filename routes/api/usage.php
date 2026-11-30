<?php

use App\Http\Controllers\Api\V1\BillingMetersController;
use App\Http\Controllers\Api\V1\MeterEventsController;
use App\Http\Controllers\Api\V1\MeterEventSummariesController;
use App\Http\Controllers\Api\V1\UsageCorrectionsController;
use App\Http\Controllers\Api\V1\UsageRecordsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:billing_meters,read')->group(function (): void {
    Route::get('billing/meters', [BillingMetersController::class, 'index']);
    Route::get('billing/meters/{meter}', [BillingMetersController::class, 'show']);
    Route::get('billing/meters/{meter}/event_summaries', [MeterEventSummariesController::class, 'index']);
    Route::get('billing/usage_corrections', [UsageCorrectionsController::class, 'index']);
    Route::get('billing/usage_corrections/{usageCorrection}', [UsageCorrectionsController::class, 'show']);
});

Route::middleware('billing.scope:billing_meters,write')->group(function (): void {
    Route::post('billing/meters', [BillingMetersController::class, 'store']);
    Route::post('billing/meters/{meter}', [BillingMetersController::class, 'update']);
    Route::post('billing/meters/{meter}/deactivate', [BillingMetersController::class, 'deactivate']);
    Route::post('billing/meters/{meter}/reactivate', [BillingMetersController::class, 'reactivate']);
});

Route::middleware('billing.scope:billing_meter_events,write')->group(function (): void {
    Route::post('billing/meter_events', [MeterEventsController::class, 'store']);
    Route::post('billing/meter_event_adjustments', [MeterEventsController::class, 'adjust']);
});

Route::post('subscription_items/{subscriptionItem}/usage_records', [UsageRecordsController::class, 'store'])
    ->middleware('billing.scope:subscription_items,write');

Route::get('subscription_items/{subscriptionItem}/usage_record_summaries', [UsageRecordsController::class, 'summaries'])
    ->middleware('billing.scope:subscription_items,read');
