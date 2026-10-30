<?php

use App\Http\Controllers\Api\V1\CustomersController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:customers,read')->group(function (): void {
    Route::get('customers', [CustomersController::class, 'index']);
    Route::get('customers/{customer}', [CustomersController::class, 'show']);
});

Route::post('customers', [CustomersController::class, 'store'])->middleware('billing.scope:customers,write');
