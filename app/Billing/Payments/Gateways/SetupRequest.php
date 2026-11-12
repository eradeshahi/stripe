<?php

namespace App\Billing\Payments\Gateways;

use App\Models\CheckoutSession;
use Carbon\CarbonImmutable;

/** A mode=setup checkout session to open at the gateway: the customer saves a method, nothing is charged. */
final readonly class SetupRequest
{
    public function __construct(
        public CheckoutSession $session,
        public string $customerId,
        // Our return route (/c/setup/{token}): the return is verified server-to-server like a payment return.
        public string $returnUrl,
        public string $cancelUrl,
        public CarbonImmutable $expiresAt,
        public ?string $customerEmail = null,
        public ?string $customerName = null,
        public ?string $gatewayCustomer = null,
    ) {}

    public function idempotencyKey(): string
    {
        return "setup_{$this->session->id}";
    }
}
