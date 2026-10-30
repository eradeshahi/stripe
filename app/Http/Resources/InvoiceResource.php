<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Invoice */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing('lines');

        return [
            'id' => $this->id,
            'object' => 'invoice',
            'number' => $this->number,
            'customer' => $this->customer_id,
            'subscription' => $this->subscription_id,
            'status' => $this->status->value,
            'billing_reason' => $this->billing_reason->value,
            'collection_method' => $this->collection_method->value,
            'currency' => $this->currency,
            'lines' => [
                'object' => 'list',
                'data' => InvoiceLineItemResource::collection($this->lines),
            ],
            'period_start' => $this->period_start?->getTimestamp(),
            'period_end' => $this->period_end?->getTimestamp(),
            'subtotal' => $this->subtotal,
            'discount' => $this->discount_id,
            'total_discount_amount' => $this->total_discount_amount,
            'total' => $this->total,
            'starting_balance' => $this->starting_balance,
            'ending_balance' => $this->ending_balance,
            'amount_due' => $this->amount_due,
            'amount_paid' => $this->amount_paid,
            'amount_remaining' => $this->amount_remaining,
            'due_date' => $this->due_date?->getTimestamp(),
            'attempt_count' => $this->attempt_count,
            'next_payment_attempt' => $this->next_payment_attempt?->getTimestamp(),
            'paid_out_of_band' => $this->paid_out_of_band,
            'status_transitions' => [
                'finalized_at' => $this->finalized_at?->getTimestamp(),
                'paid_at' => $this->paid_at?->getTimestamp(),
                'voided_at' => $this->voided_at?->getTimestamp(),
                'marked_uncollectible_at' => $this->marked_uncollectible_at?->getTimestamp(),
            ],
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
