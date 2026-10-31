# Billing Platform

A Stripe Billing-style subscription platform built on Laravel 13. It owns the catalog, customers, subscriptions,
invoices, discounts, usage metering, renewals, dunning and signed outbound webhooks, behind a Stripe-shaped REST API
(`/v1/...`) and a Filament dashboard (`/dashboard`).

**It never moves money.** Your own systems (or a pluggable payment provider) charge the customer. The platform tells
you when to charge (`invoice.payment_requested` webhook) and you report the result back
(`POST /v1/invoices/{id}/pay` or `/payment_failed`). Customer-present payments (`collection_method=send_invoice`,
hosted invoice, Checkout) go through a `PaymentProvider` driver whose signed callback reports the outcome.

Project status, verification and open decisions: [docs/STATUS.md](docs/STATUS.md).

Docs: [docs/integration-guide.md](docs/integration-guide.md) (merchant integration, step by step),
[docs/api.md](docs/api.md) (API reference), [docs/openapi.yaml](docs/openapi.yaml) (OpenAPI 3.1 spec),
[docs/webhooks.md](docs/webhooks.md) (events, signing, verification), [docs/PLAN.md](docs/PLAN.md) (architecture and rules).
The OpenAPI file is generated: edit `resources/openapi/*.php` (descriptions, object schemas) or the code, then run
`php artisan docs:openapi`; `--check` exits non-zero when the file is stale (the test suite runs it).

## Requirements

- PHP 8.4 with the usual Laravel extensions (`pdo_sqlite` or `pdo_mysql`/`pdo_pgsql`, `mbstring`, `openssl`)
- Composer 2 (on this machine: `php C:/wamp64/bin/php/php8.4.15/composer.phar`)
- SQLite for development and tests; MySQL or PostgreSQL in production

## Setup

```bash
composer install                     # also runs `php artisan filament:upgrade`
cp .env.example .env
php artisan key:generate
touch database/database.sqlite      # SQLite only (not in the repository)
php artisan migrate
php artisan filament:upgrade         # re-publish dashboard assets if composer scripts were skipped
php artisan billing:account "Acme" owner@example.com
```

`billing:account` creates an account, its owner user and one test and one live secret key. The keys and the
dashboard password are printed **once**; store them. Create more keys later under Developers > API keys in the
dashboard (secret or restricted, test or live; roll and revoke there too).

## Running

Three processes are needed (run each in its own terminal):

```bash
php artisan serve                                 # API + dashboard + hosted pages
php artisan queue:work --queue=webhooks,default   # outbound webhook delivery and other jobs
php artisan schedule:work                         # drives the billing engine (every minute)
```

In production run `queue:work` under a supervisor and call `php artisan schedule:run` from cron every minute.

The scheduler runs:

| Command | Frequency | Purpose |
|---|---|---|
| `billing:advance` | every minute | roll periods, renewal invoices, trial end, cancellations, schedules, grace/past_due, dunning, incomplete expiry |
| `billing:webhooks:dispatch-due` | every minute | queue webhook deliveries whose retry time has come |
| `billing:checkout:expire` | every minute | expire lapsed Checkout Sessions, prune old portal sessions |
| `billing:prune` | hourly | delete idempotency keys older than 24h and old request logs |
| `billing:webhooks:prune` | daily | prune old events and delivery attempts (30 days) |
| `queue:prune-failed --hours=168` | daily | drop failed queue jobs older than 7 days |
| `billing:sync-entitlements` | daily | repair customers' active entitlements (see `docs/features/entitlements.md`) |

Every entry runs `withoutOverlapping` and `onOneServer`, so several servers can run the same cron safely as long as
they share the cache store (`CACHE_STORE=database` or `redis`). Each `billing:advance` run logs its duration
(`billing:advance finished`) to the default log channel.

Without the scheduler and the queue worker nothing renews and no webhook is sent.

### Health

`php artisan billing:health` (`--json` for machine output) and `GET /health` (no auth, `503` when unhealthy) report
the engine's last finished run, queue backlog and failed jobs (last 24h), pending and overdue webhook deliveries, and
live-mode dunning counts (past_due subscriptions, invoices in dunning, payment requests and renewals the engine is
late on). Unhealthy means: no engine run for `BILLING_HEALTH_SCHEDULER_STALE_SECONDS` (300), a queue above
`BILLING_HEALTH_MAX_QUEUE_BACKLOG` (1000), or due webhooks, renewals or payment requests waiting over 15 minutes. The
command exits `1` when unhealthy and prints aggregate counts only, never tenant data; `GET /health` is public, so it
returns just the overall status and a pass/fail flag per check. `GET /up` stays Laravel's plain liveness probe.
The scheduler check reads a cache key that `billing:advance` writes, so with more than one server the cache store
must be shared (`CACHE_STORE=database` or `redis`): with `file` each server only sees its own runs and reports a false
stale scheduler, and `array` never persists between processes (`billing:health` prints a warning for it).

## Production deployment checklist

- **Environment**: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `LOG_LEVEL=info`, MySQL or
  PostgreSQL, `QUEUE_CONNECTION=database` (or redis), `CACHE_STORE=database` (or redis) shared by all servers,
  `SESSION_SECURE_COOKIE=true`. Set `BILLING_BRAND` (or `APP_NAME`) for the dashboard name. Fill every variable in
  `.env.example` that applies to you; payment provider secrets must be set or callbacks are rejected.
- **Deploy**: `composer install --no-dev -o`, `php artisan migrate --force`, `php artisan optimize`,
  `php artisan filament:upgrade`, then `php artisan queue:restart` so workers pick up the new code.
- **HTTPS** everywhere: terminate TLS in front of the app (set `TRUSTED_PROXIES` to the proxy addresses), redirect HTTP to HTTPS.
  Hosted invoice, checkout and portal pages and provider callbacks must only be served over HTTPS.
- **Cron** (one line per server; `onOneServer` keeps runs single):
  `* * * * * cd /var/www/billing && php artisan schedule:run >> /dev/null 2>&1`
- **Supervisor**: webhook delivery gets its own workers so a mail backlog never delays webhooks.

  ```ini
  [program:billing-webhooks]
  command=php /var/www/billing/artisan queue:work --queue=webhooks --sleep=1 --tries=1 --max-time=3600
  numprocs=2
  autostart=true
  autorestart=true
  stopwaitsecs=60
  user=www-data

  [program:billing-default]
  command=php /var/www/billing/artisan queue:work --queue=default --sleep=3 --max-time=3600
  numprocs=1
  autostart=true
  autorestart=true
  stopwaitsecs=60
  user=www-data
  ```

  Webhook retries are scheduled in the database, not by the queue, so `--tries=1` is right for that queue. Failed
  jobs land in `failed_jobs` (inspect with `queue:failed`, retry with `queue:retry`) and are pruned after 7 days.
- **Monitoring**: point your uptime checker at `GET /health` and alert on `503`, or run `billing:health` from your
  monitoring agent.
- **Secrets and rotation**: `APP_KEY` encrypts sessions, cookies and encrypted columns. To rotate it, move the current
  key to `APP_PREVIOUS_KEYS` (comma separated), set the new `APP_KEY`, deploy, and drop the old key once nothing needs
  it. Never lose the key: encrypted data cannot be recovered without it. Payment callback secrets accept comma
  separated values for an overlap window; webhook endpoint secrets rotate per endpoint
  (`POST /v1/webhook_endpoints/{id}/rotate_secret`). Keep `.env` out of the repository and readable only by the app
  user, or inject secrets from your platform's secret store.

## Dashboard

Open `http://localhost:8000/dashboard` and sign in with the owner email and the password printed by
`billing:account`. The top bar switches between accounts and between **test** and **live** mode. Dashboard roles:
owner, admin, developer, viewer.

## Test and live keys

- `sk_test_...` / `rk_test_...` act on test data, `sk_live_...` / `rk_live_...` on live data. The two data sets are fully
  separate, and a test event can never reach a live webhook endpoint.
- `rk_` keys are restricted per resource (`read` / `write`); a route without a declared scope is closed to them.
- Test mode has test clocks (`/v1/test_helpers/test_clocks`) to simulate time; they are not available in live mode.
  Meter events for a clock customer are stamped and checked (35 days back, 5 minutes ahead) in the clock's time.
- Send the key as `Authorization: Bearer sk_test_...`.

```bash
curl http://localhost:8000/v1/customers -u sk_test_xxx: -d email=jane@example.com -d name="Jane Doe"
```

## Configuration

Everything lives in `config/billing.php`; these environment variables override it.

| Variable | Default | Meaning |
|---|---|---|
| `BILLING_RATE_LIMIT_TEST` / `BILLING_RATE_LIMIT_LIVE` | 100 | requests per second per API key (429 + `Retry-After`) |
| `BILLING_INVOICE_PREFIX` | `INV` | default invoice number prefix |
| `BILLING_DAYS_UNTIL_DUE` | 7 | default `days_until_due` for `send_invoice` |
| `BILLING_PAYMENT_PROVIDER` | `external` | default payment provider driver (`external`, `fake`) |
| `BILLING_EXTERNAL_PAYMENT_ENDPOINT` | | base URL of the external payment service (`POST {endpoint}/payments`) |
| `BILLING_EXTERNAL_PAYMENT_TOKEN` | | bearer token sent to that service |
| `BILLING_EXTERNAL_PAYMENT_WEBHOOK_SECRET` | | secret verifying its callbacks; comma separated to rotate |
| `BILLING_EXTERNAL_PAYMENT_ALLOWED_IPS` | | optional IP/CIDR allowlist for callbacks, comma separated |
| `BILLING_EXTERNAL_PAYMENT_TEST_ENDPOINT` / `_TEST_TOKEN` / `_TEST_WEBHOOK_SECRET` | | test-mode credentials; test mode never falls back to live ones in production |
| `BILLING_FAKE_WEBHOOK_SECRET` | | secret for the local-only `fake` provider |
| `BILLING_WEBHOOK_QUEUE` | `webhooks` | queue used for webhook deliveries |
| `BILLING_WEBHOOK_ALLOW_PRIVATE` | `false` | local development only (`APP_ENV=local`): let **test-mode** endpoints point at private/loopback hosts; refused in production |
| `BILLING_WEBHOOK_EGRESS_IPS` | | comma separated IPs you tell customers to allowlist |
| `BILLING_BRAND` | `APP_NAME` | name shown in the dashboard |
| `TRUSTED_PROXIES` | | proxy IPs/CIDRs in front of the app (comma separated, or `*`); needed for real client IPs and HTTPS detection |
| `BILLING_HEALTH_SCHEDULER_STALE_SECONDS` | 300 | `billing:health` fails when the engine has not finished a run for this long |
| `BILLING_HEALTH_MAX_QUEUE_BACKLOG` | 1000 | `billing:health` fails when a queue holds more jobs |

Renewal, grace and dunning values are per-account settings (`GET/POST /v1/billing_settings` or
Settings in the dashboard) that default to the `collection` block of `config/billing.php`.

## Renewal, grace and dunning

Because the platform cannot see money, the merchant reports payments and the platform waits for the report.

1. At `current_period_end` the engine rolls the period and creates and finalizes the renewal invoice.
2. The subscription stays `active` during a **grace window** (`renewal_grace_hours`, default 24), counted from
   `current_period_end` even when the engine runs late (after scheduler downtime an expired window goes straight to
   step 4, with one immediate payment request in the dunning phase). An invoice with metered usage waits one hour for
   late meter events, so its grace window starts when it is finalized.
3. `invoice.payment_requested` is emitted immediately and then every `payment_request_interval_hours` (default 6)
   during the grace window, each with an `attempt` number and `next_request_at`. Charge the customer and report it.
4. If the invoice is still unpaid when the grace window ends, the subscription becomes `past_due`
   (`customer.subscription.updated`, `invoice.overdue`). A failure reported with `/payment_failed` during grace
   makes it `past_due` and starts dunning at once (without `invoice.overdue`).
5. Requests continue on the dunning schedule (`dunning_retry_days`, default `[1, 3, 5, 7]` days after grace).
6. `dunning_max_days` (default 14) after grace the account's `final_action` applies: `cancel`, `unpaid` or `keep_past_due`,
   optionally marking the invoice `uncollectible`. `unpaid` stops the requests for all of the subscription's open
   invoices and holds new renewals as drafts. A subscription paused with `POST /pause` stays `paused` and comes back
   `unpaid` on resume.
7. A payment report, or voiding or marking the overdue invoice `uncollectible` through the API, returns the
   subscription to `active` when nothing else is overdue. Coming back from `unpaid`, the held drafts are finalized and
   requested again (after `pause_collection` ends, if it is set), and the stopped invoices that were not yet overdue get
   requests again. Drafts kept by `pause_collection=keep_as_draft` are not released.

The customer's `delinquent` flag is set when an invoice goes overdue or an automatic charge failure is reported, and
cleared when an invoice is paid or marked `uncollectible` through the API (not by the dunning final action).

`invoice.upcoming` (preview payload) goes out once per period, `billing.collection.upcoming_invoice_days` (default 7)
before the renewal of `charge_automatically` subscriptions. `POST /v1/invoices/{id}/request_payment` re-emits a
payment request on demand without changing the schedule. Customers can also be emailed about these steps, see
[Customer emails](#customer-emails).

First invoice: with `payment_behavior=default_incomplete` (default) a subscription stays `incomplete` until its first
invoice is paid, and expires (`incomplete_expired`, invoice voided) after 23 hours. With `allow_incomplete` it is
`active` immediately and follows the renewal rules above.

### Customer emails

The platform emails your customers (only those with an email address) when an invoice is finalized or sent, paid
(receipt), a payment fails, a credit note is issued, a trial is about to end (3 days) and a subscription is canceled,
plus optional payment reminders for `invoice.payment_requested`. Nothing is sent until a mailer is configured.

Set the mailer in `.env` (Laravel's standard `MAIL_*` variables; the default `MAIL_MAILER=log` only writes mails to the log):

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=null            # or smtps for implicit TLS
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS="billing@example.com"
MAIL_FROM_NAME="${APP_NAME}"
```

Each email is a `SendCustomerNotification` job, queued on the **default** queue (3 tries, 1 and 5 minute backoff),
so the worker must listen to it: `php artisan queue:work --queue=webhooks,default`. One email is sent per event
(duplicates are suppressed), and replies go to the account's email address.

Toggles are stored per account and per mode (test and live are separate):

- **Dashboard:** Settings > Customer emails (checkboxes per email, plus Payment reminders: only for invoices sent to
  the customer, for every invoice, or never).
- **API:** `GET/POST /v1/billing_settings`, field `customer_emails`: a map of `invoice.finalized`,
  `invoice.payment_requested`, `invoice.payment_failed`, `invoice.paid` (receipt), `credit_note.created`,
  `customer.subscription.trial_will_end` and `customer.subscription.deleted` to a boolean. `invoice.sent` (an
  explicit send or resend) always emails and has no toggle; a credit note created with `email_type=none` is never
  emailed. For `invoice.payment_requested`, `null` (default) emails only
  `send_invoice` invoices, `true` all invoices, `false` none. Only the keys you send change.

### Dashboard roles

| Role | Gate | Can do |
|---|---|---|
| owner | `billing.write`, `developers.write`, `settings.write`, `account.manage` | everything, including team members and account settings |
| admin | `billing.write`, `developers.write`, `settings.write` | create and change customers, subscriptions, invoices, catalog and discounts; API keys, webhook endpoints, test clocks; billing settings, customer emails, portal configuration |
| developer | `developers.write` | API keys, webhook endpoints and deliveries, test clocks; read-only elsewhere |
| viewer | none | read-only access to everything visible in the dashboard |

`billing.write` guards billing actions (subscriptions, invoices, coupons, prices, meters, ...), `developers.write` the
Developers section, `settings.write` the Settings page and portal configuration, `account.manage` the Team (members and roles) and Account
pages, reserved for the owner.

## Webhook security in short

Events are signed (`Billing-Signature: t=...,v1=...`, HMAC-SHA256 with the endpoint's `whsec_` secret, 5 minute
tolerance), secrets can be rotated with an overlap window, delivery re-checks that event and endpoint share the same
account and mode, destinations are resolved and blocked when private or reserved (SSRF), redirects are never followed,
and live endpoints require HTTPS. Inbound payment callbacks are HMAC-signed with timestamp tolerance and replay
protection. Details and verification snippets: [docs/webhooks.md](docs/webhooks.md).

## Production database

Tests only run on SQLite; production needs **MySQL 8.0+ (or MariaDB 10.5+)** or **PostgreSQL 13+**.

- MySQL: InnoDB with `utf8mb4` and the default `DYNAMIC` row format (long index prefixes up to 3072 bytes), and keep
  `strict => true` in `config/database.php` (`ONLY_FULL_GROUP_BY` is assumed). Keep the default case-insensitive
  `utf8mb4_unicode_ci` collation; ids are lowercase ULIDs and searches lower-case both sides, so nothing depends on it.
- Keep `config/app.php` on `UTC`: stored times are naive UTC datetimes.
- The `2026_11_03_010000_production_database_portability` migration widens columns that SQLite never enforced and,
  on MySQL/MariaDB, turns every `TIMESTAMP` column into `DATETIME` (TIMESTAMP ends in 2038). New migrations should use
  `dateTime()` / `datetimes()` instead of `timestamp()` / `timestamps()`, and keep index names within 64 characters
  (a test checks this). Lengths must cover the API's validation limits: MySQL and Postgres reject longer values.
- `lockForUpdate()` row locks, `insertOrIgnore` (invoice number sequences, notification dedupe) and
  `whereLike` searches are portable; Postgres matches case-insensitively via `ILIKE`.
- MySQL rewrites JSON columns, so object keys in `metadata` and stored event payloads may come back reordered.
- Queue workers use the `database` driver; on MySQL 8 and Postgres it claims jobs with `SKIP LOCKED`.


To run the suite against MySQL (the default suite uses in-memory SQLite), create an empty `billing_test` database and run
`php vendor/bin/phpunit -c phpunit.mysql.xml` (override `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` in the environment;
defaults 127.0.0.1:3407, root, no password). Verified on MySQL 8.4: all migrations and the full suite pass; four
SQLite query-plan checks are skipped.

## Tests

```bash
php artisan test
php artisan test tests/Feature/Invoices      # one module
```

Time-based behavior is tested with `$this->travelTo()`. Tests use an in-memory SQLite database.
