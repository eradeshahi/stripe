<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\PaymentLinkItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PaymentLinkItem */
class PaymentLinkItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $price = $this->price;
        $subtotal = $price && $this->quantity !== null ? $price->amountForQuantity($this->quantity) : 0;

        return [
            'id' => $this->id,
            'object' => 'item',
            'adjustable_quantity' => $this->adjustable_quantity
                ? ['enabled' => true, 'minimum' => $this->adjustable_quantity['minimum'], 'maximum' => $this->adjustable_quantity['maximum']]
                : ['enabled' => false, 'minimum' => null, 'maximum' => null],
            'amount_discount' => 0,
            'amount_subtotal' => $subtotal,
            'amount_tax' => 0,
            'amount_total' => $subtotal,
            'currency' => $price?->currency,
            'description' => $price?->product?->name,
            'price' => Expand::value($request, 'price', $this->price_id, Expand::has($request, 'price') ? $price : null, PriceResource::class),
            'quantity' => $this->quantity,
            'tax_rates' => $this->tax_rates ?? [],
        ];
    }
}
