<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\SubscriptionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SubscriptionItem */
class SubscriptionItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $this->resource->loadMissing('price');
        $price = $this->price;
        $recurring = $price->isRecurring();
        // The legacy plan shows the amount in the currency the subscription bills.
        $billed = $price->billedIn($this->subscription?->currency);

        $priceRequest = $request;

        if (Expand::has($request, 'items.data.price.product') || Expand::has($request, 'price.product')) {
            $priceRequest = $request->duplicate();
            $priceRequest->attributes->set('billing.expand', ['product']);
        }

        return [
            'id' => $this->id,
            'object' => 'subscription_item',
            'subscription' => $this->subscription_id,
            'price' => PriceResource::make($price)->resolve($priceRequest),
            'plan' => $recurring ? [
                'id' => $price->id,
                'object' => 'plan',
                'amount' => $billed->unit_amount,
                'currency' => $billed->currency,
                'interval' => $price->recurring_interval->value,
                'interval_count' => $price->recurring_interval_count,
                'usage_type' => $price->usage_type->value,
                'product' => $price->product_id,
            ] : null,
            'quantity' => $this->quantity,
            'tax_rates' => $this->tax_rates ?? [],
            'discounts' => $this->subscription?->relationLoaded('discounts')
                ? $this->subscription->discounts->where('subscription_item_id', $this->id)->pluck('id')->values()->all()
                : [],
            'current_period_start' => $this->subscription?->current_period_start?->getTimestamp(),
            'current_period_end' => $this->subscription?->current_period_end?->getTimestamp(),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
