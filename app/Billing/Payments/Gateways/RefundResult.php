<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\RefundStatus;

/** The gateway's answer to refund(). Pending refunds are settled later with POST /v1/payments/{id}/refunds/{id}. */
final readonly class RefundResult
{
    public function __construct(
        public RefundStatus $status,
        public ?string $reference = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
    ) {}

    public static function succeeded(string $reference): self
    {
        return new self(RefundStatus::Succeeded, $reference);
    }

    public static function pending(string $reference): self
    {
        return new self(RefundStatus::Pending, $reference);
    }

    public static function failed(string $code, string $message, ?string $reference = null): self
    {
        return new self(RefundStatus::Failed, $reference, $code, $message);
    }
}
