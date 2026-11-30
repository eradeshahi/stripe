<?php

use App\Http\Controllers\Api\V1\BillingSettingsController;
use App\Http\Controllers\Api\V1\DunningPoliciesController;
use Illuminate\Support\Facades\Route;

Route::get('billing_settings', [BillingSettingsController::class, 'show'])->middleware('billing.scope:billing_settings,read');
Route::post('billing_settings', [BillingSettingsController::class, 'update'])->middleware('billing.scope:billing_settings,write');

Route::middleware('billing.scope:billing_settings,read')->group(function (): void {
    Route::get('billing/dunning_policies', [DunningPoliciesController::class, 'index']);
    Route::get('billing/dunning_policies/{dunningPolicy}', [DunningPoliciesController::class, 'show']);
});

Route::middleware('billing.scope:billing_settings,write')->group(function (): void {
    Route::post('billing/dunning_policies', [DunningPoliciesController::class, 'store']);
    Route::post('billing/dunning_policies/{dunningPolicy}', [DunningPoliciesController::class, 'update']);
    Route::delete('billing/dunning_policies/{dunningPolicy}', [DunningPoliciesController::class, 'destroy']);
});
