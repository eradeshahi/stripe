<?php

declare(strict_types=1);

return [
    'payment' => [
        'endpoint' => env('PAYMENT_SERVICE_ENDPOINT'),
        'token' => env('PAYMENT_SERVICE_TOKEN'),
        'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),
    ],
    'discount' => [
        'endpoint' => env('DISCOUNT_SERVICE_ENDPOINT'),
    ],
];

