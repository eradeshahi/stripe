<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\Coupon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Coupon */
class CouponResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($this->trashed()) {
            return ['id' => $this->public_id, 'object' => 'coupon', 'deleted' => true];
        }

        return self::payload($this->resource, $request);
    }

    /** Full object, also for deleted coupons (embedded in discounts that keep referencing them). */
    public static function payload(Coupon $coupon, Request $request): array
    {
        $data = [
            'id' => $coupon->public_id,
            'object' => 'coupon',
            'amount_off' => $coupon->amount_off,
            'percent_off' => $coupon->percent_off,
            'currency' => $coupon->currency,
            'duration' => $coupon->duration->value,
            'duration_in_months' => $coupon->duration_in_months,
            'max_redemptions' => $coupon->max_redemptions,
            'redeem_by' => $coupon->redeem_by?->getTimestamp(),
            'times_redeemed' => $coupon->times_redeemed,
            'valid' => $coupon->isRedeemable(),
            'name' => $coupon->name,
            'metadata' => (object) ($coupon->metadata ?? []),
            'created' => $coupon->created_at?->getTimestamp(),
            'livemode' => $coupon->livemode,
        ];

        if (Expand::has($request, 'applies_to')) {
            $data['applies_to'] = ['products' => array_values($coupon->applies_to_products ?? [])];
        }

        return $data;
    }
}
