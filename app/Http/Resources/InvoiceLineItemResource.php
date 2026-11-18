<?php

namespace App\Http\Resources;

use App\Models\InvoiceLineItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoiceLineItem */
class InvoiceLineItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $invoice = $this->relationLoaded('invoice') ? $this->invoice : null;

        return [
            'id' => $this->id,
            'object' => 'line_item',
            'livemode' => (bool) $this->livemode,
            'invoice' => $this->invoice_id,
            'currency' => $invoice?->currency,
            'description' => $this->description === '' ? null : $this->description,
            'quantity' => $this->quantity,
            'unit_amount' => $this->unit_amount,
            'amount' => $this->chargedAmount(),
            'subtotal' => $this->chargedAmount(),
            'discountable' => (bool) $this->discountable,
            'discounts' => $this->discount_ids ?? [],
            'discount_amounts' => $this->discount_amounts ?? [],
            'taxes' => array_map(fn (array $tax) => [
                'amount' => $tax['amount'],
                'tax_behavior' => $tax['inclusive'] ? 'inclusive' : 'exclusive',
                'taxable_amount' => $tax['taxable_amount'] ?? null,
                'tax_rate_details' => ['tax_rate' => $tax['tax_rate']],
            ], $this->taxes ?? []),
            'pretax_credit_amounts' => $this->pretax_credit_amounts ?? [],
            'proration' => (bool) $this->proration,
            'price' => $this->price_id,
            'subscription_item' => $this->subscription_item_id,
            'parent' => $this->parent($invoice),
            'pricing' => $this->price_id ? [
                'type' => 'price_details',
                'price_details' => ['price' => $this->price_id, 'product' => $this->product_id],
                'unit_amount_decimal' => (string) $this->unit_amount,
            ] : null,
            'period' => [
                'start' => $this->period_start?->getTimestamp(),
                'end' => $this->period_end?->getTimestamp(),
            ],
            'usage' => $this->usage,
            'metadata' => (object) ($this->metadata ?? []),
        ];
    }

    /** @return array<string, mixed>|null */
    private function parent(mixed $invoice): ?array
    {
        $subscription = $invoice?->subscription_id;

        if ($this->subscription_item_id) {
            return [
                'type' => 'subscription_item_details',
                'subscription_item_details' => [
                    'subscription' => $subscription,
                    'subscription_item' => $this->subscription_item_id,
                    'proration' => (bool) $this->proration,
                    'invoice_item' => $this->invoice_item_id,
                ],
            ];
        }

        return $this->invoice_item_id ? [
            'type' => 'invoice_item_details',
            'invoice_item_details' => [
                'invoice_item' => $this->invoice_item_id,
                'proration' => (bool) $this->proration,
                'subscription' => $subscription,
            ],
        ] : null;
    }
}
