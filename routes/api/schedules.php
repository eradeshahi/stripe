<?php

use App\Http\Controllers\Api\V1\SubscriptionSchedulesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:subscription_schedules,read')->group(function (): void {
    Route::get('subscription_schedules', [SubscriptionSchedulesController::class, 'index']);
    Route::get('subscription_schedules/{subscriptionSchedule}', [SubscriptionSchedulesController::class, 'show']);
});

Route::middleware('billing.scope:subscription_schedules,write')->group(function (): void {
    Route::post('subscription_schedules', [SubscriptionSchedulesController::class, 'store']);
    Route::post('subscription_schedules/{subscriptionSchedule}', [SubscriptionSchedulesController::class, 'update']);
    Route::post('subscription_schedules/{subscriptionSchedule}/release', [SubscriptionSchedulesController::class, 'release']);
    Route::post('subscription_schedules/{subscriptionSchedule}/cancel', [SubscriptionSchedulesController::class, 'cancel']);
});
