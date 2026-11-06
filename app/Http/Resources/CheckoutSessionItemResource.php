<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\CheckoutSessionItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CheckoutSessionItem */
class CheckoutSessionItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'item',
            'amount_subtotal' => $this->amount_subtotal,
            'amount_discount' => $this->amount_discount,
            'amount_tax' => $this->amount_tax,
            'amount_total' => $this->amount_total,
            'currency' => $this->currency,
            'description' => $this->description,
            'price' => Expand::value($request, 'price', $this->price_id, Expand::has($request, 'price') ? $this->price : null, PriceResource::class),
            'quantity' => $this->quantity,
        ];
    }
}
