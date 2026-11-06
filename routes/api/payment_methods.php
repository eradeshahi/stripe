<?php

use App\Http\Controllers\Api\V1\PaymentMethodsController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:payment_methods,read')->group(function (): void {
    Route::get('payment_methods', [PaymentMethodsController::class, 'index']);
    Route::get('payment_methods/{payment_method}', [PaymentMethodsController::class, 'show']);
    Route::get('customers/{customer}/payment_methods', [PaymentMethodsController::class, 'forCustomer']);
    Route::get('customers/{customer}/payment_methods/{payment_method}', [PaymentMethodsController::class, 'showForCustomer']);
});

Route::middleware('billing.scope:payment_methods,write')->group(function (): void {
    Route::post('payment_methods', [PaymentMethodsController::class, 'store']);
    Route::post('payment_methods/{payment_method}', [PaymentMethodsController::class, 'update']);
    Route::post('payment_methods/{payment_method}/attach', [PaymentMethodsController::class, 'attach']);
    Route::post('payment_methods/{payment_method}/detach', [PaymentMethodsController::class, 'detach']);
});
