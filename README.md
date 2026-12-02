# Billing Platform

A Stripe Billing-style subscription platform built on Laravel 13. It owns the catalog, customers, subscriptions,
invoices, discounts, usage metering, renewals, dunning and signed outbound webhooks, behind a Stripe-shaped REST API
(`/v1/...`) and a Filament dashboard (`/dashboard`).

**It never moves money.** Your own systems (or a pluggable payment provider) charge the customer. The platform tells
you when to charge (`invoice.payment_requested` webhook) and you report the result back
(`POST /v1/invoices/{id}/pay` or `/payment_failed`). Customer-present payments (`collection_method=send_invoice`,
hosted invoice, Checkout) go through a payment gateway the merchant connected (drivers included: Zarinpal, Saman/SEP, Stripe,
PayPal; more are one class each: [docs/features/payment-gateways.md](docs/features/payment-gateways.md)); without one,
billing keeps working on the merchant's reports.

## Why this exists

The purpose of this project is to take the gaps that teams keep running into with processor-owned subscription
billing, and close each one with an engineering design whose guarantee can be checked, not just claimed.

Subscription billing is mostly sold as part of a payment processor. That couples four things that should be separate:
deciding what a customer owes, collecting the money, the record of how an amount was reached, and the timeline of a
subscription. Most of the pain teams report with Stripe Billing comes from that coupling, and since 2024 the market has
moved further towards it: Stripe acquired Metronome, Adyen acquired Orb, and Kong acquired OpenMeter. Stripe now
documents most of these limits itself.

This engine takes the other position. It speaks the Stripe Billing API you already know (customers, prices,
subscriptions, invoices, test clocks), keeps all billing state in your own database, and never touches money. It
decides what is owed and when, asks *your* collector to collect through signed `invoice.payment_requested` webhooks
(any gateway, a bank transfer, or your accounts-receivable team), and records what you report back.

Each problem below is stated as Stripe's documentation described it in November 2026, then the design that answers
it, what that design guarantees, and the test or command that proves the guarantee. The reasoning behind each design,
including the alternatives that were rejected and what each choice costs, is in [docs/decisions](docs/decisions/README.md).

### 1. Billing is locked to the processor that collects

**Problem.** Payments collected outside Stripe lose Smart Retries, recovery emails and the hosted invoice page, and
still pay the 0.7% Billing fee. Stripe exports card data only to a PCI Level 1 processor and has no export of
subscriptions, so moving processors means rebuilding every subscription.

**Design.** Billing and money meet at one seam, `GatewayDriver`. A gateway is a driver; having none is a normal state.
The renewal timeline emits `invoice.payment_requested`, whoever collects answers with `POST /v1/invoices/{id}/pay`
(full, partial or out of band) or `/payment_failed`, and billing reacts the same way in every case.

**Guarantee.** Switching or adding a processor changes a driver, not your subscriptions, invoices or history.

**Proof.** `tests/Feature/PaymentGateways/NoGatewayTest.php` (billing with no gateway at all), the per-driver tests in
`tests/Feature/PaymentGateways`, and [docs/integration-guide.md](docs/integration-guide.md).

### 2. Dunning assumes the processor charges the card

**Problem.** A custom retry schedule allows three retries, there is no grace window separate from retries, Smart
Retries do not apply to money collected elsewhere, and a true pause is unavailable for invoice-billed subscriptions.
Retry and final-action settings are set at the account level, and the subscription status is the only access signal,
so "enterprise customers get a month, self-serve customers three days" or "cut access on day 3, keep collecting until
day 21" is logic every team writes in its own application.

**Design.** One timeline per invoice, independent of who collects: an immediate payment request, requests every few
hours during a grace window, `past_due` when it ends, requests on configurable retry days, then a final action
(`cancel`, `unpaid` or `keep_past_due`). Every deadline is computed from `current_period_end`, never from when the
scheduler happened to run. `POST /pause` freezes the whole timeline (grace, dunning, repeating coupons, schedule
phases, trial end) and credits the unused time, for invoice-billed subscriptions too.

The schedule is an object, `billing.dunning_policy`, assigned to a subscription or a customer (precedence:
subscription, customer, account settings) and validated as a whole. Losing access is a separate deadline,
`access_cutoff_days`: at the cutoff the subscription gets `access_suspended_at` and loses its entitlements while its
status stays `past_due` and payment requests continue; a payment that clears the overdue invoices restores access in
the same transaction. Every payment request names the policy it follows.

**Guarantee.** A late or stopped scheduler changes when work happens, not what it decides: deadlines stay anchored and
skipped attempts are counted. Patience is per customer, and access never depends on how many retries are left.

**Proof.** `tests/Feature/Renewal/RenewalTest.php` and `tests/Feature/Probe/RenewalProbeTest.php` cover renewals
processed late and catch-up past dunning deadlines, `tests/Feature/Subscriptions/PauseEdgeCasesTest.php` the pause
rules, `tests/Feature/Renewal/DunningPolicyTest.php` policy precedence and the access cutoff;
[docs/STATUS.md](docs/STATUS.md) records the runs with one minute, three days and twenty days of downtime.

### 3. An invoice cannot be explained or reproduced later

**Problem.** Proration discounts are itemized only by opt-in since September 2025, older subscriptions follow other
proration rules than new ones, and an immutable export of the usage behind an invoice is still on Stripe's roadmap.
When a customer disputes an amount, the record of how it was reached is not kept.

**Design.** Amounts are integers in minor units. Every invoice line stores its discount, credit and tax shares. A
metered line stores where its quantity came from (`usage`: meter, aggregation, window, events counted, raw value and
`computed_at`). Every finalized invoice stores the `calculation_version` of the rules that produced it.

**Guarantee.** A finalized invoice can be recomputed from what it stored. `php artisan billing:invoices:verify`
replays the money math of every line and total with the same calculator, recounts the usage of every metered line from
the meter events as they stood at `computed_at`, and reports any difference.

**Proof.** `tests/Feature/Invoices/InvoiceVerifyTest.php` replays invoices with discounts, inclusive and exclusive
tax, a proration, a one-off item and metered usage without a difference, and catches a tampered line.

### 4. Usage that arrives late is silently lost

**Problem.** Meter events are accepted up to 35 days back, but usage that arrives after its invoice is finalized
appears on no invoice. Nothing tells you it happened.

**Design.** `billing:usage:reconcile` (hourly) recounts every finalized metered line whose meter received or cancelled
an event after the line was counted. The difference becomes a `billing.usage_correction` with a
`billing.usage_correction.created` event. By default (`late_usage=invoice_next`) it goes to the customer's next
invoice as a pending item, positive for late usage and negative for a cancelled event. With `late_usage=record` it is
only recorded. Each line is locked while it is recounted and corrected once per change.

**Guarantee.** No usage is dropped without a trace: every difference is either billed or listed in
`GET /v1/billing/usage_corrections`.

**Proof.** `tests/Feature/Usage/UsageCorrectionsTest.php` covers late usage, its cancellation, the `record` setting and
usage of a later period.

### 5. Your application and the processor drift apart

**Problem.** Webhook order is not guaranteed and payloads can be stale, so integrations mirror the processor's state
into their own database and reconcile it; a widely shared guide to doing that has over 6,000 GitHub stars, and in 2026
Stripe took over a sync engine built for the purpose. A test clock holds three customers.

**Design.** The engine is the source of truth for billing state. Every event is written in the same database
transaction as the change it describes and delivered at least once, signed, with rotation and SSRF protection. Every
event carries `object_version`, a counter per object raised in that transaction, so a receiver keeps the highest
version it has seen and drops anything older. Test clocks hold 100 customers by default
(`BILLING_TEST_CLOCK_MAX_CUSTOMERS`).

**Guarantee.** No state change without its event and no event without its state change, and per object the event
order is the commit order.

**Proof.** `tests/Feature/Probe/CrashProbeTest.php`, the MySQL concurrency tests in `tests/Feature/Concurrency`,
`tests/Feature/Webhooks/WebhooksTest.php` and `tests/Feature/Probe/WebhookSecurityProbeTest.php`.

### 6. There is no way out, and "compatible" is rarely tested

**Problem.** Stripe has no export of subscriptions, so leaving means recreating every subscription by hand, usually
in a hurry. Billing tools that call themselves Stripe-compatible are seldom tested with the client libraries merchants
actually run.

**Design.** `php artisan billing:import:stripe {account} [--live] [--dry-run]` copies products (keeping their ids),
prices, customers with their balances, and active or trialing subscriptions. It only reads from Stripe, records every
imported object so a re-run imports only what is new, refuses a key or object of the other mode, and copies each
subscription with its current period and no invoice, so this engine bills from the period end and nothing is billed
twice. What it cannot copy faithfully (metered prices, discounts, tax rates) it skips with a reason instead of
approximating. A dry run performs the whole import in a transaction and rolls it back. Compatibility is tested with
`stripe/stripe-php` itself.

**Guarantee.** Moving is incremental and reversible until the first renewal here: the source account is never
written to, and each subscription changes owner at its own period end.

**Proof.** `tests/Feature/Import/StripeImportTest.php` (pagination, skips, dry run, re-run, mode safety, and the first
renewal after cutover with the carried-over credit) and `tests/Feature/Sdk/StripeSdkCompatibilityTest.php` (a
subscription lifecycle, idempotency keys, `paid_out_of_band`, auto-pagination, error types, and Stripe's webhook
verifier accepting this engine's signatures).

### Check the claims yourself

```bash
php artisan test --filter='DunningPolicyTest|UsageCorrectionsTest|InvoiceVerifyTest|StripeImportTest|StripeSdkCompatibilityTest|CrashProbeTest|RenewalProbeTest'
php artisan billing:invoices:verify --days=35   # replay recent finalized invoices; non-zero exit on any difference
php artisan billing:import:stripe <account> --dry-run   # with STRIPE_IMPORT_KEY set to a test-mode read-only key
```

### What it is not, yet

Not a payment processor, a tax service, or a metering platform for hundreds of thousands of events per second. The
gateway drivers are tested against simulated responses only and still need runs in each gateway's sandbox. The Stripe
import leaves subscriptions with discounts or tax, metered prices and invoice history to be moved by hand, and only the
PHP library is tested for compatibility. See [docs/STATUS.md](docs/STATUS.md) for what is verified and what is open.

### How it was built

The problems were chosen from research into what teams report about processor-owned billing, checked against the
vendors' own documentation. The architecture, the rules the code follows ([docs/PLAN.md](docs/PLAN.md)) and every
design decision, with the alternatives that were rejected ([docs/decisions](docs/decisions/README.md)), were made by
the author. The implementation was AI-assisted and accepted only once it was verified: over 1,000 feature tests,
concurrency tests on MySQL, crash and downtime probes, invoice replay, and a compatibility suite that drives the API
with Stripe's own client library. The engineering here is in choosing the problems, deciding the design, and proving
that the result does what the README says.

Project status, verification and open decisions: [docs/STATUS.md](docs/STATUS.md).

Docs: [docs/integration-guide.md](docs/integration-guide.md) (merchant integration, step by step),
[docs/api.md](docs/api.md) (API reference), [docs/openapi.yaml](docs/openapi.yaml) (OpenAPI 3.1 spec),
[docs/webhooks.md](docs/webhooks.md) (events, signing, verification), [docs/PLAN.md](docs/PLAN.md) (architecture and rules).
Feature guides: see [Features](#features) below.
The OpenAPI file is generated: edit `resources/openapi/*.php` (descriptions, object schemas) or the code, then run
`php artisan docs:openapi`; `--check` exits non-zero when the file is stale (the test suite runs it).

## Features

Beyond the core (customers, catalog, discounts, invoices, credit notes, subscriptions and schedules, usage billing,
renewal and dunning, payments, events and webhooks, test clocks, Checkout and the customer portal), each of these
has its own guide with the API, dashboard, events and known gaps:

| Feature | Guide |
|---|---|
| Entitlements: features, product features, active entitlements | [docs/features/entitlements.md](docs/features/entitlements.md) |
| Saved payment methods and off-session charges | [docs/features/payment-methods.md](docs/features/payment-methods.md) |
| Reports (report runs as CSV) and dashboard exports | [docs/features/reports.md](docs/features/reports.md) |
| Quotes with a hosted accept page and PDF | [docs/features/quotes.md](docs/features/quotes.md) |
| Payment links and embeddable pricing tables | [docs/features/payment-links.md](docs/features/payment-links.md) |
| Credit grants and billing thresholds | [docs/features/credits-thresholds.md](docs/features/credits-thresholds.md) |
| Multi-currency prices, automatic tax, pending updates | [docs/features/pricing-tax-pending.md](docs/features/pricing-tax-pending.md) |
| Self-service signup, live access review, `/platform` console | [docs/features/onboarding-admin.md](docs/features/onboarding-admin.md) |
| Persian localization and RTL | [docs/features/persian.md](docs/features/persian.md) |
| PHP SDK (`sdk/php`) | [docs/features/sdk-php.md](docs/features/sdk-php.md) |

## Requirements

- PHP 8.4 with `curl`, `bcmath`, `mbstring`, `openssl`, `intl` and a PDO driver (`pdo_sqlite`, `pdo_mysql` or `pdo_pgsql`)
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
npm ci && npm run build              # the dashboard theme (Tailwind classes of the app's own views)
php artisan billing:account "Acme" owner@example.com
```

Run `npm run build` again after changing views under `resources/views/filament`, `resources/views/components` or
`app/Filament`: their Tailwind classes are compiled into the theme.

`billing:account` creates an account, its owner user and one test and one live secret key. The keys and the
dashboard password are printed **once**; store them. At first sign-in the owner must replace that password and set
up two-factor authentication (see [Dashboard security](#dashboard-security)). Create more keys later under
Developers > API keys in the dashboard (secret or restricted, test or live; roll and revoke there too).

## Running

Three processes are needed (run each in its own terminal):

```bash
php artisan serve                                 # API + dashboard + hosted pages
php artisan queue:work --queue=webhooks,default   # outbound webhook delivery and other jobs
php artisan schedule:work                         # drives the billing engine (every minute)
```

In production run `queue:work` under a supervisor and call `php artisan schedule:run` from cron every minute
(samples in [`deploy/`](deploy), see the checklist below).

**SQLite and the worker**: the web server and the worker share one SQLite file, and SQLite has a single writer. The
`sqlite` connection therefore defaults to `busy_timeout=5000`, WAL and `BEGIN IMMEDIATE` transactions
(`DB_BUSY_TIMEOUT`, `DB_JOURNAL_MODE`, `DB_TRANSACTION_MODE`), and the worker rolls back any half-open transaction
between jobs, so "database is locked" no longer ends in "cannot start a transaction within a transaction". It is still
the slowest setup under load: **run MySQL locally** (`DB_CONNECTION=mysql`) when you work with the queue worker and the
scheduler together, and keep SQLite for the test suite.

The scheduler runs:

| Command | Frequency | Purpose |
|---|---|---|
| `billing:advance` | every minute | roll periods, renewal invoices, trial end, cancellations, schedules, grace/past_due, dunning, incomplete expiry |
| `billing:webhooks:dispatch-due` | every minute | queue webhook deliveries whose retry time has come |
| `billing:checkout:expire` | every minute | expire lapsed Checkout Sessions, prune old portal sessions |
| `billing:usage:reconcile` | hourly | recount finalized metered lines whose usage changed afterwards and record or invoice the difference (`late_usage`) |
| `billing:invoices:verify` | on demand | replay finalized invoices (money math and metered usage) and list every difference; exits non-zero on one |
| `billing:payments:reconcile` | every 10 minutes | ask payment gateways about connection payments still open (a verify that timed out, a customer who never came back) and cancel those unresolved after 48 h |
| `billing:prune` | hourly | delete idempotency keys older than 24h and old request logs |
| `billing:sandbox:reset` | hourly | delete the test-mode data of accounts whose sandbox reset is due, keeping keys, webhooks and settings (see `docs/features/sandbox.md`) |
| `billing:webhooks:prune` | daily | prune old events and delivery attempts (30 days; report events 400 days) |
| `queue:prune-failed --hours=168` | daily | drop failed queue jobs older than 7 days |
| `billing:sync-entitlements` | daily | repair customers' active entitlements (see `docs/features/entitlements.md`) |
| `billing:emails:expiring-cards` | daily, 09:00 | email customers whose subscription card expires at the end of next month (see [Customer emails](#customer-emails)) |

Every entry runs `withoutOverlapping` and `onOneServer`, so several servers can run the same cron safely as long as
they share the cache store (`CACHE_STORE=database` or `redis`). Each `billing:advance` run logs its duration
(`billing:advance finished`) to the default log channel. A pass is one process by default; when a pass over many
simultaneous renewals gets long, set `BILLING_ENGINE_SHARDS=4` (or run `billing:advance --shard=K/N` yourself, one
process per K): every id belongs to exactly one shard and each step is row-locked. Measured numbers and limits (the
gap-free invoice counter serializes finalizing) are in [load-test.md](load-test.md).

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
- **Deploy**: [`deploy/deploy.sh`](deploy/deploy.sh) runs `composer install --no-dev`, `npm ci` and `npm run build` (the
  dashboard theme; the server needs Node 20+), `migrate --force`, the config,
  route and view caches, `filament:optimize` and `queue:restart` (so workers pick up the new code). Back up the database first.
- **Samples** in [`deploy/`](deploy): [`supervisor-billing.conf`](deploy/supervisor-billing.conf) (queue workers),
  [`crontab`](deploy/crontab) (`schedule:run`), [`nginx-billing.conf`](deploy/nginx-billing.conf) (HTTPS site; set
  `TRUSTED_PROXIES` when another proxy or load balancer terminates TLS) and `deploy.sh`.
- **HTTPS** everywhere: terminate TLS in front of the app (set `TRUSTED_PROXIES` to the proxy addresses), redirect HTTP to HTTPS.
  Hosted invoice, checkout and portal pages and provider callbacks must only be served over HTTPS.
- **Cron** (one line per server; `onOneServer` keeps runs single; sample: `deploy/crontab`):
  `* * * * * cd /var/www/billing && php artisan schedule:run >> /dev/null 2>&1`
- **Supervisor** (sample: `deploy/supervisor-billing.conf`): webhook delivery gets its own workers so a mail backlog never delays webhooks.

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
- Test mode is a safe sandbox: payments go to a built-in simulator (test card numbers approve or decline them) or to
  a gateway's official sandbox, never to a live gateway; customer emails only reach the account's team.
- Test mode is each account's sandbox: its data is deleted on a schedule (`SANDBOX_RESET`, default monthly; each
  account can choose in Settings > Sandbox) while keys, webhooks and settings are kept. See `docs/features/sandbox.md`.
- Send the key as `Authorization: Bearer sk_test_...`.

```bash
curl http://localhost:8000/v1/customers -u sk_test_xxx: -d email=jane@example.com -d name="Jane Doe"
```

## Configuration

Everything lives in `config/billing.php`; these environment variables override it.

| Variable | Default | Meaning |
|---|---|---|
| `BILLING_RATE_LIMIT_TEST` / `BILLING_RATE_LIMIT_LIVE` | 100 | requests per second per API key (429 + `Retry-After`) |
| `BILLING_RATE_LIMIT_UNAUTHENTICATED` | 60 | `/v1` requests per minute per IP with no key or an unknown one; past it they get 429 and are not logged |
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
| `SANDBOX_RESET` | `monthly` | how often test-mode (sandbox) data is deleted: `never`, `daily`, `weekly`, `monthly` or a number of days |
| `SANDBOX_RESET_CHOICES` | `never,daily,weekly,monthly` | intervals an account may pick instead of the default |
| `SANDBOX_REAL_GATEWAYS` | | gateways without an official sandbox (Shaparak banks) that test mode may still call; otherwise their test payments are simulated |
| `SANDBOX_EMAIL_CUSTOMERS` | `false` | send test-mode customer emails to any address, not only to the account's team |
| `BILLING_TEST_CLOCK_MAX_CUSTOMERS` | 100 | customers one test clock can hold |
| `STRIPE_IMPORT_KEY` | | Stripe key `billing:import:stripe` reads from (a restricted read-only key is enough); asked for when unset |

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
   invoices and holds new renewals as drafts. A paused subscription is frozen, so its invoices never reach this step
   while it is paused (see [Pausing](#pausing)).
7. A payment report, or voiding or marking the overdue invoice `uncollectible` through the API, returns the
   subscription to `active` when nothing else is overdue. Coming back from `unpaid`, the held drafts are finalized and
   requested again (after `pause_collection` ends, if it is set), and the stopped invoices that were not yet overdue get
   requests again. Drafts kept by `pause_collection=keep_as_draft` are not released.

**Access cutoff.** With `access_cutoff_days` set (billing settings or a dunning policy, below `dunning_max_days`), a
`past_due` subscription loses its entitlements that many days after dunning starts while requests continue: it gets
`access_suspended_at` (the cutoff time, not the time the engine ran), and its status stays `past_due`. Step 7 clears it.

**Dunning policies.** Steps 2 to 6 use the subscription's `dunning_policy`, else its customer's, else the billing
settings. A policy (`POST /v1/billing/dunning_policies`) holds the whole schedule: `renewal_grace_hours`,
`payment_request_interval_hours`, `dunning_retry_days`, `dunning_max_days`, `final_action`, `mark_uncollectible` and
`access_cutoff_days`. Each payment request carries `dunning_policy` and `access_cutoff_at`.

### Pausing

There are two ways to pause, with different meanings:

- **`POST /v1/subscriptions/{id}/pause`** (status `paused`) is a **full freeze** until it is resumed: the engine does
  not roll periods, create renewal invoices, send `invoice.upcoming` or `trial_will_end`, or run schedule phase
  changes; every open invoice of the subscription stops collection (no `invoice.payment_requested`, no grace, past_due,
  `invoice.overdue`, dunning or final action, no customer emails). The unused rest of the paid period, from the pause to
  `current_period_end`, becomes a pending credit (`proration=true`, "Unused time ... while paused") that the first
  invoice after resume deducts; `proration_behavior=none` skips it. Metered usage up to the pause moment is billed on
  the resume invoice. Usage records are rejected while paused (`409`); meter events are accepted (they belong to the
  customer) but usage reported while paused is never billed. `resumes_at` schedules an automatic resume. A scheduled
  `cancel_at` still ends a paused subscription; its final invoice bills usage up to the pause and the pending credit.
- **`POST /v1/subscriptions/{id}/resume`** starts a **new period at the resume moment** (`billing_cycle_anchor` = now,
  period = now to now + interval) and invoices it immediately: the price minus the pause credit, plus the usage up to
  the pause. Collection starts as usual (grace window, requests). Frozen open invoices continue where they stopped,
  with their grace, request and dunning times (and a `send_invoice` due date) shifted by the time they were frozen, so
  the paused time never counts. The status is `active`, or `past_due` when a resumed invoice was already overdue.
  `billing_cycle_anchor=unchanged` keeps the anchor and charges the prorated stub to the next boundary instead. A trial
  paused midway resumes `trialing` with its remaining trial time. Nothing the pause froze is lost: repeating coupons
  of the subscription, schedule phases still running at the pause and the trial end move by the paused time;
  `cancel_at_period_end` follows the new period, and a `cancel_at` credit is recomputed against it (pausing replaces
  that credit, so the two never overlap).
- **`pause_collection`** (Stripe's field on `POST /v1/subscriptions/{id}`) keeps periods and billing running but
  collects nothing: invoices created meanwhile follow its `behavior` (`keep_as_draft`, `void`, `mark_uncollectible`)
  and, unlike Stripe, already-open invoices get no payment requests or dunning while it is set. When it is unset (or
  `resumes_at` passes) their timeline is shifted by the paused time and collection resumes.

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
plus optional payment reminders for `invoice.payment_requested`. Like Stripe, three more emails are off until you turn
them on: upcoming renewal reminders, expiring card reminders and refund receipts (below). Nothing is sent until a
mailer is configured.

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

- **Dashboard:** Settings > Customer emails (checkboxes per email, the renewal reminder lead time, plus Payment
  reminders: only for invoices sent to the customer, for every invoice, or never).
- **API:** `GET/POST /v1/billing_settings`, field `customer_emails`: a map of `invoice.finalized`,
  `invoice.payment_requested`, `invoice.payment_failed`, `invoice.paid` (receipt), `credit_note.created`,
  `customer.subscription.trial_will_end` and `customer.subscription.deleted` to a boolean. `invoice.sent` (an
  explicit send or resend) always emails and has no toggle; a credit note created with `email_type=none` is never
  emailed. For `invoice.payment_requested`, `null` (default) emails only
  `send_invoice` invoices, `true` all invoices, `false` none. Only the keys you send change.

The opt-in emails (keys in `customer_emails`, all `false` by default):

| Key | Email | When | Once per |
|---|---|---|---|
| `invoice.upcoming` | Renewal reminder: date, amount (the invoice preview's `amount_due`), what renews, a "Manage subscription" portal link | `renewal_reminder_days` (3, 7, 15 or 30; default 7) before `current_period_end` of an `active` or `past_due` subscription, from the `billing:advance` pass. Not for trials (the trial email covers them), subscriptions ending at period end or by `cancel_at`, paused ones, `pause_collection`, or a renewal that would bill nothing | subscription period |
| `payment_method.card_expiring` | Expiring card: brand, last 4, expiry, an "Update payment method" portal link | daily (`billing:emails:expiring-cards`, 09:00), in the month before a card expires, when a live subscription is charged to it (its `default_payment_method`, else the customer's default). Only `card` methods; a card that is not what any subscription charges, for example because the customer's default is another card, gets nothing | card and expiry |
| `refund.succeeded` | Refund receipt: amount, date, the payment and invoice it refunds, a link to the invoice | `refund.created` with status `succeeded`, or `refund.updated` to `succeeded`; never for pending, failed or canceled refunds | refund |

The renewal reminder is separate from the `invoice.upcoming` webhook (fixed `upcoming_invoice_days`, only
`charge_automatically`): it follows its own lead time and covers `send_invoice` subscriptions too. Test clocks: the
reminder is replayed at its moment when a clock advances (also past the renewal), and the expiring card check runs for
clock customers at their clock's frozen time. `invoice.paid` is the payment receipt; no second one is sent for payments.

Portal links in these emails open the customer portal once (like every portal link) and wait up to 7 days to be
opened, so a customer who needs the portal again later gets a new link from you (`POST /v1/billing_portal/sessions`).
Opening such a link shows an "Open portal" button and only pressing it uses the link, so mail scanners that fetch
every link do not use it up. Links of a deleted customer stop working at once. Values in customer emails (names,
product names) are plain text: Markdown in them is not rendered as links.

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

### Dashboard security

The dashboard controls real billing, so sign-in follows OWASP ASVS L2 / NIST 800-63B. Code: `app/Security`,
`app/Filament/Auth`, `app/Http/Middleware/EnforceSessionTimeouts.php` and `EnforceDashboardSecurity.php`; settings in
`config/security.php`; tests in `tests/Feature/Security`.

- **Passwords**: 12 to 128 characters, no composition rules; refused when on the local common-password list
  (`resources/security/common-passwords.txt`), when they contain the user's email or name, and (when
  `AUTH_PASSWORD_BREACH_CHECK` is on, the default in production) when HaveIBeenPwned knows them (k-anonymity: only 5
  characters of the SHA-1 leave the server). Changing the password or email on the profile needs the current
  password; an email change is confirmed from the new address and announced to the old one (both links on `APP_URL`).
- **Password reset** (`/dashboard/password-reset/request`): the same answer and the same duration for known and
  unknown emails; at most 3 requests per email (silently) and 10 per IP per hour. Tokens are hashed at rest, single
  use, expire after 30 minutes and are replaced by a newer request or any password change. The link is built on
  `APP_URL`, never on the request's Host header. A reset (like any password change) signs out every other session,
  rotates the remember token, emails "your password was changed", and does not sign the user in, so the next login
  still asks for the second factor.
- **Two-factor authentication**: authenticator app (TOTP) with 8 recovery codes, shown once, hashed at rest and
  single use; regenerating them needs the password, disabling 2FA needs the password and a current code. Owners and
  admins (`DASHBOARD_MFA_REQUIRED_ROLES`) cannot use the dashboard until they enroll; an owner can require it of every
  member (Settings > Account).
- **Sign-in**: one generic error for every failure. Throttled per email + IP (5 failures, then a 1 minute lockout that
  doubles up to 1 hour) and per IP (30 failures in 15 minutes); a wrong second factor counts as a failure. After 10
  consecutive failures from any IP the user is locked: the correct password fails like a wrong one until the
  single-use link emailed to them (valid 24 hours) or an owner (Team > Unlock) lifts it. Existing sessions are not
  ended by a lock, so attackers cannot log users out by failing on purpose. "Remember me" is not offered. Throttles
  are keyed on the stored address, so case, accent or width variants that a MySQL collation matches share them.
- **Sessions**: a new session id at sign-in and on account or live-mode switches; ended server side after 30 minutes
  idle (widget polling does not count) and 12 hours in total, at logout, on a password change and with "Log out
  other sessions" (Settings > Security). Cookies are `HttpOnly`, `SameSite=Lax`, and `Secure` by default in
  production. The Security page lists active sessions (database session driver), recent sign-ins and known devices.
  Dashboard pages cannot be framed (`X-Frame-Options: DENY`), and pages opened from an emailed token link (reset,
  invitation, unlock) send no `Referer`. Emails that carry a token are encrypted while queued.
- **Sensitive actions** ask for the password again unless it was entered in the last 15 minutes: creating, rolling and
  revoking API keys; adding or editing webhook endpoints, revealing or rolling their secrets; adding, removing or
  changing the role of team members, unlocking them, changing the account's 2FA requirement; the first switch to live mode in a session (a stored live mode is not reused by
  a new session); changing the dunning final action; deleting customers. The services behind these actions check it
  too (`PasswordConfirmation::ensureRecent()`); new dashboard actions use `App\Filament\Support\SensitiveAction`.
- **Team invitations**: a new member gets a single-use link that expires after 72 hours and chooses their own
  password; only a hash of the token is stored and a new invitation replaces the pending one. An invitation stops
  working once its sender is no longer an owner of the account. Nobody receives a password by email.
- **Alerts and audit**: users are emailed on a sign-in from a new device (user agent + IP /24, or /48 for IPv6), a
  password change, 2FA turned on or off, a recovery code used and "log out other sessions". Sign-ins (success,
  failure, lockout), account locks and unlocks, password reset requested and completed, 2FA changes and invitations
  are written to `security_events` (also for unknown emails, never with passwords or codes) and to the audit log of
  every account the user belongs to, in both modes. Role changes were already audited.

| Variable | Default | Meaning |
|---|---|---|
| `DASHBOARD_IDLE_TIMEOUT` | 30 | minutes without activity before the session ends |
| `DASHBOARD_SESSION_LIFETIME` | 720 | absolute session lifetime in minutes |
| `DASHBOARD_PASSWORD_CONFIRM_SECONDS` | 900 | how long a password confirmation unlocks sensitive actions |
| `DASHBOARD_LOGIN_MAX_ATTEMPTS` / `_LOCKOUT_SECONDS` / `_MAX_LOCKOUT_SECONDS` | 5 / 60 / 3600 | per email + IP throttle |
| `DASHBOARD_LOGIN_IP_MAX_ATTEMPTS` / `DASHBOARD_LOGIN_IP_DECAY_SECONDS` | 30 / 900 | per IP throttle |
| `DASHBOARD_ACCOUNT_LOCK_THRESHOLD` | 10 | consecutive failures that lock the user |
| `DASHBOARD_RESET_MAX_PER_EMAIL` / `DASHBOARD_RESET_MAX_PER_IP` | 3 / 10 | password reset requests per hour |
| `DASHBOARD_MFA_REQUIRED_ROLES` | `owner,admin` | roles that must use 2FA |
| `DASHBOARD_INVITATION_HOURS` | 72 | invitation link lifetime |
| `AUTH_PASSWORD_BREACH_CHECK` | `true` in production | HaveIBeenPwned check for new passwords |
| `SESSION_SECURE_COOKIE` | `true` in production | `Secure` session cookie |

Emails use the configured mailer (`MAIL_MAILER=log` locally writes them, including reset and invitation links, to the
log). Run the queue worker in production: security emails are queued so that, for example, a reset request takes
the same time whether or not the email exists. Use the database session driver (the default) so the Security page
can list sessions; the server-side session checks work with any driver.

## Webhook security in short

Events are signed (`Billing-Signature: t=...,v1=...`, HMAC-SHA256 with the endpoint's `whsec_` secret, 5 minute
tolerance), secrets can be rotated with an overlap window, delivery re-checks that event and endpoint share the same
account and mode, destinations are resolved and blocked when private or reserved (SSRF), redirects are never followed,
and live endpoints require HTTPS. Inbound payment callbacks are HMAC-signed with timestamp tolerance and replay
protection. Details and verification snippets: [docs/webhooks.md](docs/webhooks.md).

## Production database

The default suite runs on SQLite; production needs **MySQL 8.0+ (or MariaDB 10.5+)** or **PostgreSQL 13+**.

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
- Postgres: the code was reviewed statically for strict `GROUP BY`, boolean literals, case sensitivity, JSON paths,
  integer width (`signature_t` is 64-bit), identifier length (63 characters), NUL bytes (`/v1` rejects them) and unique
  violations inside transactions (a violation aborts the whole transaction on Postgres, so the catching code uses its own
  savepoint). No Postgres server was available during development: **the CI `pgsql` job is the first real Postgres run**,
  so expect to fix whatever it finds.


To run the suite against MySQL (the default suite uses in-memory SQLite), create an empty `billing_test` database and run
`php vendor/bin/phpunit -c phpunit.mysql.xml` (override `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` in the environment;
defaults 127.0.0.1:3407, root, no password). Verified on MySQL 8.4: all migrations and the full suite pass; four
SQLite query-plan checks are skipped.

PostgreSQL works the same way with `php vendor/bin/phpunit -c phpunit.pgsql.xml` (database `billing_test`; defaults
127.0.0.1:5432, user `postgres`, no password; `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` override them).

GitHub Actions ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)) runs the suite on SQLite, MySQL 8.4 and
PostgreSQL 16, the SDK unit suite, `docs:openapi --check`, and Pint over the whole tree.
`.gitattributes` forces LF line endings for PHP files.

## Tests

```bash
php artisan test
php artisan test tests/Feature/Invoices      # one module
vendor/bin/phpunit -c sdk/php/phpunit.xml    # PHP SDK unit suite
```

Time-based behavior is tested with `$this->travelTo()`. Tests use an in-memory SQLite database.

## License

MIT, for the platform and the PHP SDK (`sdk/php`). See [LICENSE](LICENSE).
