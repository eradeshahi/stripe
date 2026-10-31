<?php

use App\Http\Controllers\Api\V1\CreditBalanceController;
use App\Http\Controllers\Api\V1\CreditGrantsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:billing_credit_grants,read')->group(function (): void {
    Route::get('billing/credit_grants', [CreditGrantsController::class, 'index']);
    Route::get('billing/credit_grants/{creditGrant}', [CreditGrantsController::class, 'show']);
});

Route::middleware('billing.scope:billing_credit_grants,write')->group(function (): void {
    Route::post('billing/credit_grants', [CreditGrantsController::class, 'store']);
    Route::post('billing/credit_grants/{creditGrant}', [CreditGrantsController::class, 'update']);
    Route::post('billing/credit_grants/{creditGrant}/expire', [CreditGrantsController::class, 'expire']);
    Route::post('billing/credit_grants/{creditGrant}/void', [CreditGrantsController::class, 'void']);
});

Route::get('billing/credit_balance_summary', [CreditBalanceController::class, 'summary'])
    ->middleware('billing.scope:billing_credit_balance_summary,read');

Route::middleware('billing.scope:billing_credit_balance_transactions,read')->group(function (): void {
    Route::get('billing/credit_balance_transactions', [CreditBalanceController::class, 'index']);
    Route::get('billing/credit_balance_transactions/{creditBalanceTransaction}', [CreditBalanceController::class, 'show']);
});
