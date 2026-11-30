<?php

use App\Billing\Payments\Gateways\Drivers\MellatDriver;
use App\Billing\Payments\Gateways\Drivers\ParsianDriver;
use App\Billing\Payments\Gateways\Drivers\PasargadDriver;
use App\Billing\Payments\Gateways\Drivers\PaypalDriver;
use App\Billing\Payments\Gateways\Drivers\SepDriver;
use App\Billing\Payments\Gateways\Drivers\StripeDriver;
use App\Billing\Payments\Gateways\Drivers\ZarinpalDriver;

return [

    'api_version' => '2026-10-30',

    // Name shown in the dashboard.
    'brand' => env('BILLING_BRAND') ?: env('APP_NAME', 'Billing'),

    // Load balancer / TLS terminator addresses (comma separated, or * to trust the direct peer). Needed for the
    // real client IP (provider callback IP allowlist, request logs) and HTTPS detection behind a proxy.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // billing:health and GET /health: unhealthy when the engine has not finished a run for this long, a queue
    // holds more jobs than this, or due work (webhooks, renewals, payment requests) waits longer than lag_minutes.
    'health' => [
        'scheduler_stale_seconds' => (int) env('BILLING_HEALTH_SCHEDULER_STALE_SECONDS', 300),
        'max_queue_backlog' => (int) env('BILLING_HEALTH_MAX_QUEUE_BACKLOG', 1000),
        'lag_minutes' => 15,
    ],

    'test_clocks' => [
        // Customers per clock; every advance runs the engine for all of them, so this bounds one advance's work.
        'max_customers' => (int) env('BILLING_TEST_CLOCK_MAX_CUSTOMERS', 100),
    ],

    'rate_limit' => [
        'test_per_second' => (int) env('BILLING_RATE_LIMIT_TEST', 100),
        'live_per_second' => (int) env('BILLING_RATE_LIMIT_LIVE', 100),
        // Requests with no key or an unknown one, per IP.
        'unauthenticated_per_minute' => (int) env('BILLING_RATE_LIMIT_UNAUTHENTICATED', 60),
    ],

    'request_log_retention_days' => 30,

    // billing:advance processes per minute (1 = one process). Raise it when a pass over all due renewals gets slow.
    'engine_shards' => (int) env('BILLING_ENGINE_SHARDS', 1),

    // The dashboard overview may show a metrics snapshot this old when newer writes have outdated it.
    'metrics' => ['max_stale_seconds' => (int) env('BILLING_METRICS_MAX_STALE', 120)],

    'invoice_number_prefix' => env('BILLING_INVOICE_PREFIX', 'INV'),

    'default_days_until_due' => (int) env('BILLING_DAYS_UNTIL_DUE', 7),

    // Per-account defaults for GET/POST /v1/billing_settings (renewal grace, payment requests, dunning).
    // billing:import:stripe reads the key from here, else asks for it. A restricted read-only key is enough.
    'import' => [
        'stripe_key' => env('STRIPE_IMPORT_KEY'),
    ],

    'collection' => [
        'renewal_grace_hours' => 24,
        'payment_request_interval_hours' => 6,
        'dunning_retry_days' => [1, 3, 5, 7],
        'dunning_max_days' => 14,
        // cancel | unpaid | keep_past_due
        'final_action' => 'cancel',
        'mark_uncollectible' => false,
        // Days after dunning starts when a past_due subscription loses access while requests continue (null = never).
        'access_cutoff_days' => null,
        'incomplete_expiry_hours' => 23,
        // Usage that changes after its invoice was finalized: invoice_next (the difference goes on the next invoice) or record.
        'late_usage' => 'invoice_next',
        // invoice.upcoming goes out this many days before a renewal (charge_automatically only).
        'upcoming_invoice_days' => 7,
        // invoice.will_be_due goes out this many days before an open send_invoice invoice's due date (0 = never).
        'will_be_due_days' => 3,
    ],

    'payments' => [
        'default' => env('BILLING_PAYMENT_PROVIDER', 'external'),

        // Gateway drivers merchants can connect (dashboard Settings > Payment gateways, /v1/payment_gateways).
        // Adding a gateway = one GatewayDriver class + one line here, see docs/features/payment-gateways.md.
        'drivers' => [
            'zarinpal' => ZarinpalDriver::class,
            'sep' => SepDriver::class,
            'mellat' => MellatDriver::class,
            'parsian' => ParsianDriver::class,
            'pasargad' => PasargadDriver::class,
            'stripe' => StripeDriver::class,
            'paypal' => PaypalDriver::class,
        ],

        // Inbound callbacks older or newer than this many seconds (X-Timestamp) are rejected.
        'callback_tolerance_seconds' => 300,

        // billing:payments:reconcile asks the gateway about connection payments still open after min_age_minutes;
        // unresolved after cutoff_hours they are canceled (abandoned).
        'reconcile' => [
            'min_age_minutes' => (int) env('BILLING_PAYMENT_RECONCILE_MIN_AGE_MINUTES', 5),
            'cutoff_hours' => (int) env('BILLING_PAYMENT_RECONCILE_CUTOFF_HOURS', 48),
        ],

        // Platform providers (env-configured, shared by all accounts): the fallback when an account has no
        // connection of its own that can collect. 'default' above picks one.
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
                // Test-mode credentials. In production, test mode never falls back to the live ones above.
                'test' => [
                    'endpoint' => env('BILLING_EXTERNAL_PAYMENT_TEST_ENDPOINT'),
                    'token' => env('BILLING_EXTERNAL_PAYMENT_TEST_TOKEN'),
                    'webhook_secret' => env('BILLING_EXTERNAL_PAYMENT_TEST_WEBHOOK_SECRET'),
                ],
            ],

            // Built-in payment simulator: test mode only, in every environment; never contacts a gateway. It takes
            // test-mode payments when nothing else can, and every test payment of a gateway without a sandbox.
            'sandbox' => [],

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
        // Subscription and payment-failure events feed the 12-month reports, so they outlive the others.
        'report_event_retention_days' => (int) env('BILLING_REPORT_EVENT_RETENTION_DAYS', 400),
        'max_endpoints' => 16,
        // Owners, admins and developers are told once per failing streak after this long (0 = only when it is disabled).
        'failing_notice_after_hours' => 24,
        // Local development only: lets test-mode endpoints point at private/loopback hosts.
        'allow_private_in_test' => (bool) env('BILLING_WEBHOOK_ALLOW_PRIVATE', false),
        'egress_ips' => array_filter(explode(',', (string) env('BILLING_WEBHOOK_EGRESS_IPS', ''))),
    ],

    // Self-service signup at /dashboard/register (docs/features/onboarding-admin.md).
    'signup' => [
        // Off in production unless BILLING_SIGNUP_ENABLED=true; on by default for APP_ENV=local.
        'enabled' => (bool) env('BILLING_SIGNUP_ENABLED', env('APP_ENV') === 'local'),
        // Successful signups per IP per hour.
        'max_per_hour' => (int) env('BILLING_SIGNUP_MAX_PER_HOUR', 5),
        'blocked_email_domains' => [
            'mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'trashmail.com',
            'yopmail.com', 'getnada.com', 'sharklasers.com', 'throwawaymail.com', 'dispostable.com',
        ],
        // Reject domains with neither MX nor A records (needs outbound DNS).
        'check_email_mx' => (bool) env('BILLING_SIGNUP_CHECK_MX', false),
        // How long the one-time test key stays revealable after signup.
        'key_reveal_days' => 7,
    ],

    // The overview checklist is shown to accounts younger than this while steps are open.
    'onboarding' => [
        'checklist_days' => 30,
    ],

    // Test mode is each account's sandbox: its data is wiped on a schedule, its setup is kept (docs/features/sandbox.md).
    'sandbox' => [
        // never, daily, weekly, monthly or a number of days. Accounts may pick one of `choices` instead.
        'reset' => env('SANDBOX_RESET', 'monthly'),
        'choices' => array_values(array_filter(array_map('trim', explode(',', (string) env('SANDBOX_RESET_CHOICES', 'never,daily,weekly,monthly'))))),
        // Gateways without an official sandbox (Shaparak banks) are simulated in test mode. List a driver key here only
        // when the bank issued you a test terminal and you want test mode to call its test endpoint.
        'real_gateways' => array_values(array_filter(array_map('trim', explode(',', (string) env('SANDBOX_REAL_GATEWAYS', ''))))),
        // Test-mode customer emails go only to the account's own team (as Stripe does); true sends them to customers too.
        'email_customers' => (bool) env('SANDBOX_EMAIL_CUSTOMERS', false),
        // Test-mode tables that survive a reset. Every other table with account_id + livemode is emptied.
        'keep' => [
            'api_keys', 'audit_logs', 'webhook_endpoints', 'payment_gateways', 'billing_portal_configurations',
            'billing_settings', 'dunning_policies', 'tax_settings', 'tax_registrations', 'tax_rules',
        ],
    ],

];
