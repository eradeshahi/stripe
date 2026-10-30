<?php

use App\Http\Controllers\Api\V1\TestClocksController;
use App\Http\Middleware\RequireTestMode;
use Illuminate\Support\Facades\Route;

Route::prefix('test_helpers')->middleware(RequireTestMode::class)->group(function (): void {
    Route::middleware('billing.scope:test_clocks,read')->group(function (): void {
        Route::get('test_clocks', [TestClocksController::class, 'index']);
        Route::get('test_clocks/{clock}', [TestClocksController::class, 'show']);
    });

    Route::middleware('billing.scope:test_clocks,write')->group(function (): void {
        Route::post('test_clocks', [TestClocksController::class, 'store']);
        Route::post('test_clocks/{clock}/advance', [TestClocksController::class, 'advance']);
        Route::delete('test_clocks/{clock}', [TestClocksController::class, 'destroy']);
    });
});
