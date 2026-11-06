<?php

use App\Http\Controllers\Api\V1\TaxRegistrationsController;
use App\Http\Controllers\Api\V1\TaxSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('tax/settings', [TaxSettingsController::class, 'show'])->middleware('billing.scope:tax_settings,read');
Route::post('tax/settings', [TaxSettingsController::class, 'update'])->middleware('billing.scope:tax_settings,write');

Route::middleware('billing.scope:tax_registrations,read')->group(function (): void {
    Route::get('tax/registrations', [TaxRegistrationsController::class, 'index']);
    Route::get('tax/registrations/{registration}', [TaxRegistrationsController::class, 'show']);
});

Route::middleware('billing.scope:tax_registrations,write')->group(function (): void {
    Route::post('tax/registrations', [TaxRegistrationsController::class, 'store']);
    Route::post('tax/registrations/{registration}', [TaxRegistrationsController::class, 'update']);
});
