<?php

use App\Http\Controllers\HostedCheckoutController;
use App\Http\Controllers\HostedQuoteController;
use App\Http\Controllers\PortalController;
use Illuminate\Support\Facades\Route;

// Customer-facing pages. The URL secret (checkout) or the access cookie (portal) is the only credential; the
// tenant context always comes from the stored session row, never from the request.
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/c/pay/{token}', [HostedCheckoutController::class, 'show']);
    Route::post('/c/pay/{token}', [HostedCheckoutController::class, 'submit']);

    Route::get('/q/{token}', [HostedQuoteController::class, 'show']);
    Route::post('/q/{token}/accept', [HostedQuoteController::class, 'accept']);
    Route::get('/q/{token}/pdf', [HostedQuoteController::class, 'pdf']);

    Route::get('/p/{token}', [PortalController::class, 'open']);
    Route::get('/portal', [PortalController::class, 'home']);
    Route::get('/portal/return', [PortalController::class, 'leave']);
    Route::post('/portal/invoices/{invoice}/pay', [PortalController::class, 'pay']);
    Route::get('/portal/subscriptions/{subscription}/cancel', [PortalController::class, 'cancelForm']);
    Route::post('/portal/subscriptions/{subscription}/cancel', [PortalController::class, 'cancel']);
    Route::post('/portal/subscriptions/{subscription}/reactivate', [PortalController::class, 'reactivate']);
    Route::get('/portal/subscriptions/{subscription}/update', [PortalController::class, 'updateForm']);
    Route::post('/portal/subscriptions/{subscription}/update', [PortalController::class, 'update']);
    Route::get('/portal/subscriptions/{subscription}/update/confirm', [PortalController::class, 'confirmForm']);
    Route::post('/portal/subscriptions/{subscription}/update/confirm', [PortalController::class, 'confirm']);
    Route::post('/portal/payment_methods/{method}/default', [PortalController::class, 'defaultPaymentMethod']);
    Route::get('/portal/customer', [PortalController::class, 'customerForm']);
    Route::post('/portal/customer', [PortalController::class, 'customerUpdate']);
    Route::post('/portal/subscriptions/{subscription}/promotion_code', [PortalController::class, 'promotionCode'])->middleware('throttle:10,1,portal-promo');
});
