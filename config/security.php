<?php

// Dashboard (Filament panel) account security. API keys are covered by config/billing.php.
return [

    'session' => [
        'idle_timeout_minutes' => (int) env('DASHBOARD_IDLE_TIMEOUT', 30),
        'absolute_lifetime_minutes' => (int) env('DASHBOARD_SESSION_LIFETIME', 720),
    ],

    // Sensitive actions (API keys, webhook secrets, team, live mode, final action, deleting customers).
    'password_confirmation_seconds' => (int) env('DASHBOARD_PASSWORD_CONFIRM_SECONDS', 900),

    'login' => [
        // Per email + IP: lockout after this many failures, doubling on each further lockout up to the cap.
        'max_attempts' => (int) env('DASHBOARD_LOGIN_MAX_ATTEMPTS', 5),
        'lockout_seconds' => (int) env('DASHBOARD_LOGIN_LOCKOUT_SECONDS', 60),
        'max_lockout_seconds' => (int) env('DASHBOARD_LOGIN_MAX_LOCKOUT_SECONDS', 3600),
        // Per IP, any email.
        'ip_max_attempts' => (int) env('DASHBOARD_LOGIN_IP_MAX_ATTEMPTS', 30),
        'ip_decay_seconds' => (int) env('DASHBOARD_LOGIN_IP_DECAY_SECONDS', 900),
        // Consecutive failures (any IP) that lock the user until an emailed unlock link or an owner unlocks it.
        'account_lock_threshold' => (int) env('DASHBOARD_ACCOUNT_LOCK_THRESHOLD', 10),
        'unlock_link_hours' => 24,
    ],

    'password_reset' => [
        // Per email and per IP, per hour. Over the email limit nothing is sent but the answer stays the same.
        'max_per_email' => (int) env('DASHBOARD_RESET_MAX_PER_EMAIL', 3),
        'max_per_ip' => (int) env('DASHBOARD_RESET_MAX_PER_IP', 10),
        // Every request takes at least this long, so known and unknown emails cannot be told apart by timing.
        'timebox_ms' => (int) env('DASHBOARD_RESET_TIMEBOX_MS', 750),
    ],

    'mfa' => [
        'required_roles' => array_values(array_filter(explode(',', (string) env('DASHBOARD_MFA_REQUIRED_ROLES', 'owner,admin')))),
    ],

    'invitation_hours' => (int) env('DASHBOARD_INVITATION_HOURS', 72),
];
