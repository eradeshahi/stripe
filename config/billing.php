<?php

return [

    'rate_limit' => [
        'test_per_second' => (int) env('BILLING_RATE_LIMIT_TEST', 100),
        'live_per_second' => (int) env('BILLING_RATE_LIMIT_LIVE', 100),
    ],

    'request_log_retention_days' => 30,

    'invoice_number_prefix' => env('BILLING_INVOICE_PREFIX', 'INV'),

    'default_days_until_due' => (int) env('BILLING_DAYS_UNTIL_DUE', 7),

    // An "incomplete" subscription whose first invoice is still unpaid after this long expires.
    'incomplete_expires_after_hours' => 23,

    'dunning' => [
        // charge_automatically: days to wait before each retry after a failed attempt.
        'retry_schedule_days' => [3, 5, 7],

        // send_invoice: days after the due date before the final action is taken.
        'send_invoice_grace_days' => 14,

        // What happens to the subscription once retries / grace are exhausted: cancel | unpaid | past_due.
        'final_action' => env('BILLING_DUNNING_FINAL_ACTION', 'cancel'),

        'mark_invoice_uncollectible' => true,
    ],

    'payments' => [
        'default' => env('BILLING_PAYMENT_PROVIDER', 'external'),

        'providers' => [
            // A generic HTTP payment service: we ask it for a payment page, it calls our webhook back.
            'external' => [
                'endpoint' => env('BILLING_EXTERNAL_PAYMENT_ENDPOINT'),
                'token' => env('BILLING_EXTERNAL_PAYMENT_TOKEN'),
                'webhook_secret' => env('BILLING_EXTERNAL_PAYMENT_WEBHOOK_SECRET'),
                'timeout' => 10,
            ],
        ],
    ],

    'webhooks' => [
        'max_attempts' => 8,
    ],

];
