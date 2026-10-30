<?php

use App\Http\Controllers\Api\V1\CouponsController;
use App\Http\Controllers\Api\V1\DiscountsController;
use App\Http\Controllers\Api\V1\PromotionCodesController;
use Illuminate\Support\Facades\Route;

Route::middleware('billing.scope:coupons,read')->group(function (): void {
    Route::get('coupons', [CouponsController::class, 'index']);
    Route::get('coupons/{coupon}', [CouponsController::class, 'show']);
});

Route::middleware('billing.scope:coupons,write')->group(function (): void {
    Route::post('coupons', [CouponsController::class, 'store']);
    Route::post('coupons/{coupon}', [CouponsController::class, 'update']);
    Route::delete('coupons/{coupon}', [CouponsController::class, 'destroy']);
});

Route::middleware('billing.scope:promotion_codes,read')->group(function (): void {
    Route::get('promotion_codes', [PromotionCodesController::class, 'index']);
    Route::get('promotion_codes/{promotionCode}', [PromotionCodesController::class, 'show']);
});

Route::middleware('billing.scope:promotion_codes,write')->group(function (): void {
    Route::post('promotion_codes', [PromotionCodesController::class, 'store']);
    Route::post('promotion_codes/{promotionCode}', [PromotionCodesController::class, 'update']);
});

Route::delete('customers/{customer}/discount', [DiscountsController::class, 'destroyForCustomer'])->middleware('billing.scope:customers,write');
Route::delete('subscriptions/{subscription}/discount', [DiscountsController::class, 'destroyForSubscription'])->middleware('billing.scope:subscriptions,write');
