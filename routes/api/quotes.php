<?php

use App\Http\Controllers\Api\V1\QuotesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:quotes,read')->group(function (): void {
    Route::get('quotes', [QuotesController::class, 'index']);
    Route::get('quotes/{quote}', [QuotesController::class, 'show']);
    Route::get('quotes/{quote}/line_items', [QuotesController::class, 'lineItems']);
    Route::get('quotes/{quote}/computed_upfront_line_items', [QuotesController::class, 'computedUpfrontLineItems']);
    Route::get('quotes/{quote}/pdf', [QuotesController::class, 'pdf'])->middleware('billing.limit:quote_pdf,60');
});

Route::middleware('billing.scope:quotes,write')->group(function (): void {
    Route::post('quotes', [QuotesController::class, 'store']);
    Route::post('quotes/{quote}', [QuotesController::class, 'update']);
    Route::post('quotes/{quote}/finalize', [QuotesController::class, 'finalize']);
    Route::post('quotes/{quote}/accept', [QuotesController::class, 'accept']);
    Route::post('quotes/{quote}/cancel', [QuotesController::class, 'cancel']);
});
