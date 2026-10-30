<?php

use App\Http\Controllers\Api\V1\PaymentsController;
use App\Http\Controllers\Api\V1\RefundsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:payments,read')->group(function (): void {
    Route::get('payments', [PaymentsController::class, 'index']);
    Route::get('payments/{payment}', [PaymentsController::class, 'show']);
    Route::get('payments/{payment}/refunds', [RefundsController::class, 'index']);
    Route::get('payments/{payment}/refunds/{refund}', [RefundsController::class, 'show']);
});

Route::middleware('billing.scope:payments,write')->group(function (): void {
    Route::post('payments', [PaymentsController::class, 'store']);
    Route::post('payments/{payment}/refunds', [RefundsController::class, 'store']);
    Route::post('payments/{payment}/refunds/{refund}', [RefundsController::class, 'update']);
});
