<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Discount */
class DiscountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'discount',
            'coupon' => CouponResource::make($this->coupon),
            'customer' => $this->customer_id,
            'subscription' => $this->subscription_id,
            'start' => $this->start->getTimestamp(),
            'end' => $this->end?->getTimestamp(),
        ];
    }
}
