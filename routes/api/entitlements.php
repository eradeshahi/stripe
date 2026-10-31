<?php

use App\Http\Controllers\Api\V1\ActiveEntitlementsController;
use App\Http\Controllers\Api\V1\EntitlementFeaturesController;
use App\Http\Controllers\Api\V1\ProductFeaturesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:entitlements,read')->group(function (): void {
    Route::get('entitlements/features', [EntitlementFeaturesController::class, 'index']);
    Route::get('entitlements/features/{feature}', [EntitlementFeaturesController::class, 'show']);
    Route::get('entitlements/active_entitlements', [ActiveEntitlementsController::class, 'index']);
    Route::get('entitlements/active_entitlements/{activeEntitlement}', [ActiveEntitlementsController::class, 'show']);
    Route::get('products/{product}/features', [ProductFeaturesController::class, 'index']);
    Route::get('products/{product}/features/{productFeature}', [ProductFeaturesController::class, 'show']);
});

Route::middleware('billing.scope:entitlements,write')->group(function (): void {
    Route::post('entitlements/features', [EntitlementFeaturesController::class, 'store']);
    Route::post('entitlements/features/{feature}', [EntitlementFeaturesController::class, 'update']);
    Route::post('products/{product}/features', [ProductFeaturesController::class, 'store']);
    Route::delete('products/{product}/features/{productFeature}', [ProductFeaturesController::class, 'destroy']);
});
