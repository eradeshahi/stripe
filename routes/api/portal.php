<?php

use App\Http\Controllers\Api\V1\BillingPortalConfigurationsController;
use App\Http\Controllers\Api\V1\BillingPortalSessionsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:billing_portal,read')->group(function (): void {
    Route::get('billing_portal/configurations', [BillingPortalConfigurationsController::class, 'index']);
    Route::get('billing_portal/configurations/{configuration}', [BillingPortalConfigurationsController::class, 'show']);
});

Route::middleware('billing.scope:billing_portal,write')->group(function (): void {
    Route::post('billing_portal/configurations', [BillingPortalConfigurationsController::class, 'store']);
    Route::post('billing_portal/configurations/{configuration}', [BillingPortalConfigurationsController::class, 'update']);
    Route::post('billing_portal/sessions', [BillingPortalSessionsController::class, 'store']);
});
