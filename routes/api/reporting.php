<?php

use App\Http\Controllers\Api\V1\ReportRunsController;
use Illuminate\Support\Facades\Route;

Route::prefix('reporting')->group(function (): void {
    Route::middleware('billing.scope:report_runs,read')->group(function (): void {
        Route::get('report_runs', [ReportRunsController::class, 'index']);
        Route::get('report_runs/{reportRun}', [ReportRunsController::class, 'show']);
    });

    Route::post('report_runs', [ReportRunsController::class, 'store'])->middleware('billing.scope:report_runs,write');
});
