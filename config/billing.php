<?php

return [

    'api_version' => '2026-10-30',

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

        // Inbound callbacks older or newer than this many seconds (X-Timestamp) are rejected.
        'callback_tolerance_seconds' => 300,

        'providers' => [
            // A generic HTTP payment service: we ask it for a payment page, it calls our webhook back.
            'external' => [
                'endpoint' => env('BILLING_EXTERNAL_PAYMENT_ENDPOINT'),
                'token' => env('BILLING_EXTERNAL_PAYMENT_TOKEN'),
                // Comma separated to allow secret rotation.
                'webhook_secret' => env('BILLING_EXTERNAL_PAYMENT_WEBHOOK_SECRET'),
                // Optional IP/CIDR allowlist for callbacks, comma separated in the env var.
                'allowed_ips' => array_filter(array_map('trim', explode(',', (string) env('BILLING_EXTERNAL_PAYMENT_ALLOWED_IPS', '')))),
                'timeout' => 10,
            ],

            // Local/test only; has no secret (callbacks rejected) unless one is configured.
            'fake' => [
                'webhook_secret' => env('BILLING_FAKE_WEBHOOK_SECRET'),
                'allowed_ips' => [],
            ],
        ],
    ],

    'webhooks' => [
        'queue' => env('BILLING_WEBHOOK_QUEUE', 'webhooks'),
        'retry_window_hours' => 72,
        // Delay after attempt N (live repeats the last value until the window closes; test mode stops after the list).
        'live_backoff_seconds' => [60, 300, 900, 1800, 3600, 7200, 14400, 28800, 43200],
        'test_backoff_seconds' => [1800, 7200],
        'connect_timeout' => 5,
        'timeout' => 10,
        'max_response_bytes' => 1048576,
        'stored_response_bytes' => 2000,
        'event_retention_days' => 30,
        'max_endpoints' => 16,
        // Local development only: lets test-mode endpoints point at private/loopback hosts.
        'allow_private_in_test' => (bool) env('BILLING_WEBHOOK_ALLOW_PRIVATE', false),
        'egress_ips' => array_filter(explode(',', (string) env('BILLING_WEBHOOK_EGRESS_IPS', ''))),
    ],

];
