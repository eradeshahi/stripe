<?php

use App\Http\Controllers\Api\V1\CustomerBalanceTransactionsController;
use App\Http\Controllers\Api\V1\CustomersController;
use App\Http\Controllers\Api\V1\CustomerTaxIdsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:customers,read')->group(function (): void {
    Route::get('customers', [CustomersController::class, 'index']);
    Route::get('customers/search', [CustomersController::class, 'search']);
    Route::get('customers/{customer}', [CustomersController::class, 'show'])->withTrashed();
    Route::get('customers/{customer}/balance_transactions', [CustomerBalanceTransactionsController::class, 'index'])->withTrashed();
    Route::get('customers/{customer}/balance_transactions/{transaction}', [CustomerBalanceTransactionsController::class, 'show'])->withTrashed();
    Route::get('customers/{customer}/tax_ids', [CustomerTaxIdsController::class, 'index'])->withTrashed();
    Route::get('customers/{customer}/tax_ids/{taxid}', [CustomerTaxIdsController::class, 'show'])->withTrashed();
});

Route::middleware('billing.scope:customers,write')->group(function (): void {
    Route::post('customers', [CustomersController::class, 'store']);
    Route::post('customers/{customer}', [CustomersController::class, 'update']);
    Route::delete('customers/{customer}', [CustomersController::class, 'destroy']);
    Route::post('customers/{customer}/balance_transactions', [CustomerBalanceTransactionsController::class, 'store']);
    Route::post('customers/{customer}/balance_transactions/{transaction}', [CustomerBalanceTransactionsController::class, 'update']);
    Route::post('customers/{customer}/tax_ids', [CustomerTaxIdsController::class, 'store']);
    Route::delete('customers/{customer}/tax_ids/{taxid}', [CustomerTaxIdsController::class, 'destroy']);
});
