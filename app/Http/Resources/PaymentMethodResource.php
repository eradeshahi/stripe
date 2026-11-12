<?php

namespace App\Http\Resources;

use App\Billing\Support\Expand;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PaymentMethod */
class PaymentMethodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'payment_method',
            'livemode' => $this->livemode,
            'type' => $this->type,
            'provider' => $this->provider,
            'payment_gateway' => $this->payment_gateway_id,
            'provider_reference' => $this->provider_reference,
            'origin' => $this->origin,
            'billing_details' => $this->billingDetails(),
            'customer' => Expand::value($request, 'customer', $this->customer_id, $this->customer_id && Expand::has($request, 'customer') ? $this->customer : null, CustomerResource::class),
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ] + ($this->type === 'card' ? ['card' => [
            'brand' => $this->card['brand'] ?? null,
            'last4' => $this->card['last4'] ?? null,
            'exp_month' => $this->card['exp_month'] ?? null,
            'exp_year' => $this->card['exp_year'] ?? null,
        ]] : []);
    }
}
