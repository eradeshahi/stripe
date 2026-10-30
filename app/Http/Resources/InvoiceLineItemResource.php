<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\InvoiceLineItem */
class InvoiceLineItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'line_item',
            'subscription_item' => $this->subscription_item_id,
            'price' => $this->price_id,
            'description' => $this->description,
            'quantity' => $this->quantity,
            'unit_amount' => $this->unit_amount,
            'amount' => $this->amount,
            'proration' => $this->proration,
            'period' => [
                'start' => $this->period_start?->getTimestamp(),
                'end' => $this->period_end?->getTimestamp(),
            ],
        ];
    }
}
