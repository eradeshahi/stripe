<?php

namespace App\Billing\Support;

use RuntimeException;

class UnsafeWebhookDestination extends RuntimeException
{
    /** @param  string  $reason  blocked_destination | connect */
    public function __construct(string $message, public readonly string $reason = 'blocked_destination')
    {
        parent::__construct($message);
    }
}
