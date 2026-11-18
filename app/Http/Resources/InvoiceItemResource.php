<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\InvoiceItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoiceItem */
class InvoiceItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'invoiceitem',
            'livemode' => (bool) $this->livemode,
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->relationLoaded('customer') ? $this->customer : null, CustomerResource::class),
            'invoice' => Expand::value($request, 'invoice', $this->invoice_id, $this->relationLoaded('invoice') ? $this->invoice : null, InvoiceResource::class),
            'subscription' => $this->subscription_id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'date' => $this->created_at?->getTimestamp(),
            'description' => $this->description === '' ? null : $this->description,
            'discountable' => (bool) $this->discountable,
            'discounts' => $this->discount_ids ?? [],
            'price' => $this->price_id,
            'quantity' => $this->quantity,
            'unit_amount' => $this->unit_amount,
            'proration' => (bool) $this->proration,
            'tax_rates' => $this->tax_rate_ids ?? [],
            'period' => [
                'start' => $this->period_start?->getTimestamp(),
                'end' => $this->period_end?->getTimestamp(),
            ],
            'usage' => $this->usage,
            'metadata' => (object) ($this->metadata ?? []),
        ];
    }
}
