<?php

namespace App\Billing\Payments;

use App\Billing\Enums\PaymentStatus;

/**
 * What a provider tells us about a payment, either synchronously or via its webhook.
 */
final readonly class PaymentResult
{
    public function __construct(
        public PaymentStatus $status,
        public ?string $reference = null,
        public ?string $redirectUrl = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        // Our own payment id, when the provider echoes it back (webhooks).
        public ?string $paymentId = null,
        // The provider's unique id for the callback itself; the replay ledger key.
        public ?string $callbackId = null,
        // When the provider reports what it collected, a mismatch blocks marking the payment paid.
        public ?int $amount = null,
        public ?string $currency = null,
        // A reusable token the provider returned with a successful payment (callback payment_method_details).
        public ?array $paymentMethod = null,
    ) {}

    public static function failed(string $code, string $message, ?string $reference = null): self
    {
        return new self(PaymentStatus::Failed, $reference, failureCode: $code, failureMessage: $message);
    }
}
