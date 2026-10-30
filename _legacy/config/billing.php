<?php

declare(strict_types=1);

return [
    'payment_terms_days' => env('BILLING_PAYMENT_TERMS_DAYS', 7),
    'payment_webhook_attempts' => env('BILLING_PAYMENT_WEBHOOK_ATTEMPTS', 5),
];

