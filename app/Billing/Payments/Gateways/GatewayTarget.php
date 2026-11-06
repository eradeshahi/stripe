<?php

namespace App\Billing\Payments\Gateways;

use App\Models\PaymentGateway;

/** A resolved place to collect: a merchant connection, or the platform provider when $gateway is null. */
final readonly class GatewayTarget
{
    public function __construct(
        public GatewayDriver $driver,
        public GatewayDefinition $definition,
        public ?PaymentGateway $gateway = null,
    ) {}

    /** payments.provider: the driver key ('zarinpal', 'external', ...). */
    public function provider(): string
    {
        return $this->definition->key;
    }

    public function gatewayId(): ?string
    {
        return $this->gateway?->id;
    }

    public function supports(GatewayCapability $capability): bool
    {
        return $this->definition->supports($capability);
    }

    public function label(): string
    {
        return $this->gateway?->name ?? $this->definition->label;
    }
}
