<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Coupon */
class CouponResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'coupon',
            'name' => $this->name,
            'percent_off' => $this->percent_off,
            'amount_off' => $this->amount_off,
            'currency' => $this->currency,
            'duration' => $this->duration->value,
            'duration_in_months' => $this->duration_in_months,
            'max_redemptions' => $this->max_redemptions,
            'times_redeemed' => $this->times_redeemed,
            'redeem_by' => $this->redeem_by?->getTimestamp(),
            'valid' => $this->isRedeemable(),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
