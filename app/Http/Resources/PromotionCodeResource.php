<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\PromotionCode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PromotionCode */
class PromotionCodeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $coupon = CouponResource::payload($this->coupon, $request);

        return [
            'id' => $this->id,
            'object' => 'promotion_code',
            'active' => $this->isActive(),
            'code' => $this->code,
            'promotion' => [
                'type' => 'coupon',
                'coupon' => Expand::has($request, 'promotion.coupon') ? $coupon : $coupon['id'],
            ],
            'coupon' => $coupon,
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->customer, CustomerResource::class),
            'expires_at' => $this->expires_at?->getTimestamp(),
            'max_redemptions' => $this->max_redemptions,
            'restrictions' => [
                'first_time_transaction' => $this->first_time_transaction,
                'minimum_amount' => $this->minimum_amount,
                'minimum_amount_currency' => $this->minimum_amount_currency,
            ],
            'times_redeemed' => $this->times_redeemed,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
            'livemode' => $this->livemode,
        ];
    }
}
