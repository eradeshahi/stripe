<?php

use App\Http\Controllers\Api\V1\PaymentLinksController;
use App\Http\Controllers\Api\V1\PricingTablesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:payment_links,read')->group(function (): void {
    Route::get('payment_links', [PaymentLinksController::class, 'index']);
    Route::get('payment_links/{paymentLink}', [PaymentLinksController::class, 'show']);
    Route::get('payment_links/{paymentLink}/line_items', [PaymentLinksController::class, 'lineItems']);
});

Route::middleware('billing.scope:payment_links,write')->group(function (): void {
    Route::post('payment_links', [PaymentLinksController::class, 'store']);
    Route::post('payment_links/{paymentLink}', [PaymentLinksController::class, 'update']);
});

// Pricing tables are built in the dashboard; the API only reads them (embed code, URL).
Route::get('pricing_tables/{pricingTable}', [PricingTablesController::class, 'show'])->middleware('billing.scope:pricing_tables,read');
