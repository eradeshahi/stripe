<?php

use App\Http\Controllers\Api\V1\PricesController;
use App\Http\Controllers\Api\V1\ProductsController;
use App\Http\Controllers\Api\V1\TaxRatesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:products,read')->group(function (): void {
    Route::get('products', [ProductsController::class, 'index']);
    Route::get('products/search', [ProductsController::class, 'search']);
    Route::get('products/{product}', [ProductsController::class, 'show']);
});

Route::middleware('billing.scope:products,write')->group(function (): void {
    Route::post('products', [ProductsController::class, 'store']);
    Route::post('products/{product}', [ProductsController::class, 'update']);
    Route::delete('products/{product}', [ProductsController::class, 'destroy']);
});

Route::middleware('billing.scope:prices,read')->group(function (): void {
    Route::get('prices', [PricesController::class, 'index']);
    Route::get('prices/search', [PricesController::class, 'search']);
    Route::get('prices/{price}', [PricesController::class, 'show']);
});

Route::middleware('billing.scope:prices,write')->group(function (): void {
    Route::post('prices', [PricesController::class, 'store']);
    Route::post('prices/{price}', [PricesController::class, 'update']);
});

Route::middleware('billing.scope:tax_rates,read')->group(function (): void {
    Route::get('tax_rates', [TaxRatesController::class, 'index']);
    Route::get('tax_rates/{taxRate}', [TaxRatesController::class, 'show']);
});

Route::middleware('billing.scope:tax_rates,write')->group(function (): void {
    Route::post('tax_rates', [TaxRatesController::class, 'store']);
    Route::post('tax_rates/{taxRate}', [TaxRatesController::class, 'update']);
});
