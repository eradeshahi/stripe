<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\RefundStatus;

/** A refund a gateway reports on its own (made in its dashboard, or a status change of one), keyed by the gateway's refund id. */
final readonly class RefundNotice
{
    public function __construct(
        public string $reference,
        public int $amount,
        public string $currency,
        public RefundStatus $status,
        public ?string $reason = null,
    ) {}
}
