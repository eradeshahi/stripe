<?php

use App\Http\Controllers\Api\V1\InvoiceLinesController;
use App\Http\Controllers\Api\V1\InvoicePaymentsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:invoices,read')->group(function (): void {
    Route::get('invoice_payments', [InvoicePaymentsController::class, 'index']);
    Route::get('invoice_payments/{payment}', [InvoicePaymentsController::class, 'show']);
});

Route::middleware('billing.scope:invoices,write')->group(function (): void {
    Route::post('invoices/{invoice}/lines/{line}', [InvoiceLinesController::class, 'update']);
    Route::post('invoices/{invoice}/add_lines', [InvoiceLinesController::class, 'addLines']);
    Route::post('invoices/{invoice}/update_lines', [InvoiceLinesController::class, 'updateLines']);
    Route::post('invoices/{invoice}/remove_lines', [InvoiceLinesController::class, 'removeLines']);
});
