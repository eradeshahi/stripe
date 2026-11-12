<?php

use App\Http\Controllers\Api\V1\CreditNotesController;
use App\Http\Controllers\Api\V1\InvoiceItemsController;
use App\Http\Controllers\Api\V1\InvoicesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:invoices,read')->group(function (): void {
    Route::get('invoices', [InvoicesController::class, 'index']);
    Route::get('invoices/search', [InvoicesController::class, 'search']);
    Route::get('invoices/upcoming', [InvoicesController::class, 'upcoming']);
    Route::post('invoices/create_preview', [InvoicesController::class, 'createPreview']);
    Route::get('invoices/{invoice}', [InvoicesController::class, 'show']);
    Route::get('invoices/{invoice}/lines', [InvoicesController::class, 'lines']);
});

Route::middleware('billing.scope:invoices,write')->group(function (): void {
    Route::post('invoices', [InvoicesController::class, 'store']);
    Route::post('invoices/{invoice}', [InvoicesController::class, 'update']);
    Route::delete('invoices/{invoice}', [InvoicesController::class, 'destroy']);
    Route::post('invoices/{invoice}/finalize', [InvoicesController::class, 'finalize']);
    Route::post('invoices/{invoice}/pay', [InvoicesController::class, 'pay']);
    Route::post('invoices/{invoice}/payment_failed', [InvoicesController::class, 'paymentFailed']);
    Route::post('invoices/{invoice}/request_payment', [InvoicesController::class, 'requestPayment']);
    Route::post('invoices/{invoice}/send', [InvoicesController::class, 'send']);
    Route::post('invoices/{invoice}/void', [InvoicesController::class, 'void']);
    Route::post('invoices/{invoice}/mark_uncollectible', [InvoicesController::class, 'markUncollectible']);
});

Route::middleware('billing.scope:invoiceitems,read')->group(function (): void {
    Route::get('invoiceitems', [InvoiceItemsController::class, 'index']);
    Route::get('invoiceitems/{item}', [InvoiceItemsController::class, 'show']);
});

Route::middleware('billing.scope:invoiceitems,write')->group(function (): void {
    Route::post('invoiceitems', [InvoiceItemsController::class, 'store']);
    Route::post('invoiceitems/{item}', [InvoiceItemsController::class, 'update']);
    Route::delete('invoiceitems/{item}', [InvoiceItemsController::class, 'destroy']);
});

Route::middleware('billing.scope:credit_notes,read')->group(function (): void {
    Route::get('credit_notes', [CreditNotesController::class, 'index']);
    Route::get('credit_notes/preview', [CreditNotesController::class, 'preview']);
    Route::get('credit_notes/preview/lines', [CreditNotesController::class, 'previewLines']);
    Route::get('credit_notes/{note}', [CreditNotesController::class, 'show']);
    Route::get('credit_notes/{note}/lines', [CreditNotesController::class, 'lines']);
});

Route::middleware('billing.scope:credit_notes,write')->group(function (): void {
    Route::post('credit_notes', [CreditNotesController::class, 'store']);
    Route::post('credit_notes/{note}', [CreditNotesController::class, 'update']);
    Route::post('credit_notes/{note}/void', [CreditNotesController::class, 'void']);
});
