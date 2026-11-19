<?php

use App\Http\Controllers\HostedCheckoutController;
use App\Http\Controllers\HostedQuoteController;
use App\Http\Controllers\PaymentLinkController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\PricingTableController;
use App\Http\Controllers\SandboxCheckoutController;
use App\Http\Controllers\SetupReturnController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// Customer-facing pages. The URL secret (checkout) or the access cookie (portal) is the only credential; the
// tenant context always comes from the stored session row, never from the request.
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/c/pay/{token}', [HostedCheckoutController::class, 'show']);
    // Submitting creates a customer, an invoice and an email, and tries a promotion code: far fewer per IP than views.
    Route::post('/c/pay/{token}', [HostedCheckoutController::class, 'submit'])->middleware('throttle:10,1,checkout-submit');
    Route::get('/c/setup/{token}', SetupReturnController::class)->name('checkout.setup.return');

    // The sandbox payment simulator (test mode only): approve or decline a payment with a test card.
    Route::get('/sandbox/pay/{token}', [SandboxCheckoutController::class, 'show']);
    Route::post('/sandbox/pay/{token}', [SandboxCheckoutController::class, 'decide']);

    Route::get('/q/{token}', [HostedQuoteController::class, 'show']);
    Route::post('/q/{token}/accept', [HostedQuoteController::class, 'accept']);
    Route::get('/q/{token}/pdf', [HostedQuoteController::class, 'pdf']);

    Route::get('/p/{token}', [PortalController::class, 'open']);
    Route::post('/p/{token}', [PortalController::class, 'claim']);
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
    Route::post('/portal/payment_methods/setup', [PortalController::class, 'addPaymentMethod']);
    Route::post('/portal/payment_methods/{method}/default', [PortalController::class, 'defaultPaymentMethod']);
    Route::get('/portal/customer', [PortalController::class, 'customerForm']);
    Route::post('/portal/customer', [PortalController::class, 'customerUpdate']);
    Route::post('/portal/subscriptions/{subscription}/promotion_code', [PortalController::class, 'promotionCode'])->middleware('throttle:10,1,portal-promo');
});

// Payment links and embeddable pricing tables: the public token only selects the row; tenant context comes from it.
// Read-only pages embedded on merchant sites: no session, so a page view stores nothing and sets no cookie.
Route::middleware('throttle:30,1,payment-links')->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])->group(function (): void {
    Route::get('/l/{token}', [PaymentLinkController::class, 'show']);
    Route::get('/l/{token}/confirmation', [PaymentLinkController::class, 'confirmation']);
    Route::get('/pricing-table/{token}', [PricingTableController::class, 'show']);
});
