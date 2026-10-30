<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Subscription */
class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing(['items.price', 'discounts.coupon']);

        return [
            'id' => $this->id,
            'object' => 'subscription',
            'customer' => $this->customer_id,
            'status' => $this->status->value,
            'collection_method' => $this->collection_method->value,
            'days_until_due' => $this->days_until_due,
            'currency' => $this->currency,
            'items' => [
                'object' => 'list',
                'data' => SubscriptionItemResource::collection($this->items),
            ],
            'billing_cycle_anchor' => $this->billing_cycle_anchor->getTimestamp(),
            'current_period_start' => $this->current_period_start->getTimestamp(),
            'current_period_end' => $this->current_period_end->getTimestamp(),
            'trial_start' => $this->trial_start?->getTimestamp(),
            'trial_end' => $this->trial_end?->getTimestamp(),
            'cancel_at_period_end' => $this->cancel_at_period_end,
            'canceled_at' => $this->canceled_at?->getTimestamp(),
            'ended_at' => $this->ended_at?->getTimestamp(),
            'discount' => ($discount = $this->discounts->first(fn ($d) => $d->end === null || $d->end->isFuture()))
                ? DiscountResource::make($discount)
                : null,
            'latest_invoice' => $this->latest_invoice_id,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
