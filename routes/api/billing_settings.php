<?php

use App\Http\Controllers\Api\V1\BillingSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('billing_settings', [BillingSettingsController::class, 'show'])->middleware('billing.scope:billing_settings,read');
Route::post('billing_settings', [BillingSettingsController::class, 'update'])->middleware('billing.scope:billing_settings,write');
