<?php

use App\Http\Controllers\Api\V1\SubscriptionItemsController;
use App\Http\Controllers\Api\V1\SubscriptionsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:subscriptions,read')->group(function (): void {
    Route::get('subscriptions', [SubscriptionsController::class, 'index']);
    Route::get('subscriptions/search', [SubscriptionsController::class, 'search']);
    Route::get('subscriptions/{subscription}', [SubscriptionsController::class, 'show']);
});

Route::middleware('billing.scope:subscriptions,write')->group(function (): void {
    Route::post('subscriptions', [SubscriptionsController::class, 'store']);
    Route::post('subscriptions/{subscription}', [SubscriptionsController::class, 'update']);
    Route::delete('subscriptions/{subscription}', [SubscriptionsController::class, 'destroy']);
    Route::post('subscriptions/{subscription}/resume', [SubscriptionsController::class, 'resume']);
    Route::post('subscriptions/{subscription}/pause', [SubscriptionsController::class, 'pause']);
});

Route::middleware('billing.scope:subscription_items,read')->group(function (): void {
    Route::get('subscription_items', [SubscriptionItemsController::class, 'index']);
    Route::get('subscription_items/{subscriptionItem}', [SubscriptionItemsController::class, 'show']);
});

Route::middleware('billing.scope:subscription_items,write')->group(function (): void {
    Route::post('subscription_items', [SubscriptionItemsController::class, 'store']);
    Route::post('subscription_items/{subscriptionItem}', [SubscriptionItemsController::class, 'update']);
    Route::delete('subscription_items/{subscriptionItem}', [SubscriptionItemsController::class, 'destroy']);
});
