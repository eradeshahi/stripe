<?php

namespace App\Http\Resources;

use App\Models\UsageCorrection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin UsageCorrection */
class UsageCorrectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'billing.usage_correction',
            'livemode' => (bool) $this->livemode,
            'created' => $this->created_at?->getTimestamp(),
            'customer' => $this->customer_id,
            'subscription' => $this->subscription_id,
            'invoice' => $this->invoice_id,
            'invoice_line_item' => $this->invoice_line_item_id,
            'meter' => $this->billing_meter_id,
            'price' => $this->price_id,
            'period' => [
                'start' => $this->period_start?->getTimestamp(),
                'end' => $this->period_end?->getTimestamp(),
            ],
            'quantity_before' => $this->quantity_before,
            'quantity_after' => $this->quantity_after,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'invoice_item' => $this->invoice_item_id,
        ];
    }
}
