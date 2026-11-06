<?php

namespace App\Http\Resources;

use App\Billing\Payments\Gateways\GatewayCapability;
use App\Models\PaymentGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API shape. Credentials are write-only: only masked hints are returned. Events use PaymentGatewayEventResource,
 * which leaves even the hints out.
 *
 * @mixin PaymentGateway
 */
class PaymentGatewayResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $definition = $this->definition();

        return [
            'id' => $this->id,
            'object' => 'payment_gateway',
            'livemode' => $this->livemode,
            'driver' => $this->driver,
            'name' => $this->name,
            'active' => $this->active,
            'is_default' => $this->is_default,
            'currencies' => $this->currencies,
            'capabilities' => $definition ? array_map(fn (GatewayCapability $c) => $c->value, $definition->capabilities) : [],
            'credentials' => (object) $this->credentialHints(),
            'webhook_url' => $definition?->supports(GatewayCapability::Webhook) ? $this->webhookUrl() : null,
            'return_url' => $definition?->supports(GatewayCapability::ReturnVerify) ? url('/pay/return').'/' : null,
            'metadata' => (object) ($this->metadata ?? []),
            'created' => $this->created_at?->getTimestamp(),
        ];
    }
}
