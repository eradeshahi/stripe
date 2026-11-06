<?php

namespace App\Http\Resources;

use App\Models\Discount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Discount */
class DiscountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $coupon = CouponResource::payload($this->coupon, $request);

        return [
            'id' => $this->id,
            'object' => 'discount',
            'source' => ['type' => 'coupon', 'coupon' => $coupon['id']],
            'coupon' => $coupon,
            'promotion_code' => $this->promotion_code_id,
            'customer' => $this->customer_id,
            'subscription' => $this->subscription_id,
            'subscription_item' => $this->subscription_item_id,
            'invoice' => $this->invoice_id,
            'invoice_item' => $this->invoice_item_id,
            'checkout_session' => null,
            'start' => $this->start->getTimestamp(),
            'end' => $this->end?->getTimestamp(),
        ];
    }
}
