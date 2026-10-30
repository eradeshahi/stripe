<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Price */
class PriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'price',
            'product' => $this->product_id,
            'lookup_key' => $this->lookup_key,
            'currency' => $this->currency,
            'unit_amount' => $this->unit_amount,
            'type' => $this->type,
            'recurring' => $this->isRecurring() ? [
                'interval' => $this->recurring_interval->value,
                'interval_count' => $this->recurring_interval_count,
                'usage_type' => $this->usage_type->value,
            ] : null,
            'active' => $this->active,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
