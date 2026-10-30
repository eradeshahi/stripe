<?php

namespace App\Billing\Payments;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    /** Pending and succeeded refunds both reserve part of the payment amount. */
    public function holdsAmount(): bool
    {
        return in_array($this, [self::Pending, self::Succeeded], true);
    }
}
