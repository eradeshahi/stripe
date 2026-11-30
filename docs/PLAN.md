# Billing Platform — Master Plan

A Stripe Billing–style subscription platform that **never moves money itself**. It owns the catalog,
subscriptions, invoices, discounts, usage, renewals and dunning; money is collected by the merchant's own
systems or by pluggable payment providers, which report results back through the API.

Stack: Laravel 13, PHP 8.4, SQLite (dev/tests) / MySQL or Postgres (prod), queue (database driver),
scheduler (`billing:advance` every minute). Dashboard: Filament (fallback: Livewire + Blade).

`_legacy/` holds the previous attempt. Ignore it.

---

## 1. Ground rules for everyone working on this codebase

- Mirror Stripe's API shapes and naming wherever it makes sense: object `id` prefixes, `object` field,
  unix timestamps, `metadata`, list objects, error shape, idempotency, expandable fields.
- All money is integer minor units. Never floats for money.
- Every domain status change goes through a service that records an `Event` (`EventRecorder`).
- Every tenant-owned table has `account_id` + `livemode`; every query is scoped through the `BelongsToAccount`
  global scope. Cross-account access must be impossible by construction, not by convention.
- Keep comments minimal (only non-obvious "why"). Keep tests lean: one feature test file per module covering the
  happy path plus the 2–4 riskiest edge cases. Engine/time-based behavior is tested with `$this->travelTo()`.
- No new composer packages without a clear need (allowed: `filament/filament`, `barryvdh/laravel-dompdf`).
- Run `php artisan test` before declaring work done. Never leave the suite red.
- Code layout:
  - `app/Billing/Enums`, `app/Billing/Services`, `app/Billing/Payments`, `app/Billing/Jobs`, `app/Billing/Support`
  - `app/Models` — Eloquent models (`#[Unguarded]`, `HasPrefixedId`, `BelongsToAccount`)
  - `app/Security`, `app/Filament/Auth` — dashboard sign-in security (README "Dashboard security"); gate new
    sensitive dashboard actions with `App\Filament\Support\SensitiveAction` + `PasswordConfirmation::ensureRecent()`
  - `app/Http/Controllers/Api/V1/<Resource>Controller.php`, `app/Http/Resources/<Model>Resource.php`
  - `routes/api/<module>.php` — each module owns its route file; `routes/api.php` auto-loads them all
  - `database/migrations` — each module owns its own migration files (unique timestamps per module)
  - `tests/Feature/<Module>/...`
  - `docs/specs/<module>.md` — research notes per module

## 2. Core architecture decisions

### 2.1 Tenancy, modes and keys
- `accounts` table. Dashboard `users` belong to an account (role: owner/admin/developer/viewer).
- API keys: `sk_test_…`, `sk_live_…`, restricted `rk_test_…`/`rk_live_…` with per-resource scopes
  (`read`/`write`). Stored as SHA-256 hashes plus a visible prefix/last4. Shown in full once.
- A request-scoped `BillingContext` (account + livemode) is resolved by the auth middleware (API) or the session
  (dashboard). The `BelongsToAccount` trait adds a global scope and fills `account_id`/`livemode` on create.
- Test mode and live mode are fully separate data sets. Test-mode events can only reach test-mode endpoints.
- Test mode is each account's sandbox and is wiped on a schedule by `SandboxReset`, which finds the tables to empty from
  their `account_id` + `livemode` columns. A new tenant table is wiped with no change; a new *setup* table that must
  survive a reset goes in `billing.sandbox.keep`. See [features/sandbox.md](features/sandbox.md).

### 2.2 API conventions
- Base path `/v1`, bearer auth, JSON or form bodies.
- Lists: `limit` (1–100, default 10), `starting_after`, `ending_before` → `{object:"list", data, has_more, url}`.
- `expand[]` for documented expandable fields.
- Errors: `{"error": {"type", "code", "message", "param"}}` with 400/401/402/403/404/409/429.
- `Idempotency-Key` on all POSTs (24h retention, same key + different params → 400 `idempotency_error`).
- Request id header `Request-Id: req_…`; request log stored for the dashboard (method, path, status, key, duration).
- Metadata limits: 50 keys, key ≤ 40 chars, value ≤ 500 chars.
- Country codes: one list (`App\Billing\Support\Countries`, ISO 3166-1 alpha-2) and one rule (`App\Http\Rules\CountryCode`) validate every country input (addresses, shipping, tax rates/rules/registrations, head office, billing details, checkout, portal, account). Any case is accepted and stored uppercase; a bad code is `parameter_invalid` with `param` at the field. Stored values are never re-validated on read. Dashboard selects use `Countries::names()` (intl names, Persian under `fa`).

### 2.3 Collection model (no money movement)
Two ways an invoice gets paid:
1. **Merchant-collected (default, `collection_method=charge_automatically`)**: we emit
   `invoice.payment_requested` webhooks; the merchant charges the customer however it wants and reports back:
   - `POST /v1/invoices/{id}/pay` `{payment_reference, amount?, paid_at?}` → invoice paid
   - `POST /v1/invoices/{id}/payment_failed` `{failure_code?, failure_message?}` → counts as a failed attempt
2. **Customer-present (`collection_method=send_invoice`)**: the customer pays a hosted invoice / checkout through a
   payment gateway the merchant connected (`PaymentGateway`, `pgw_`), or the env-configured platform provider; the
   driver verifies the result server-to-server (return or signed webhook) and the payment is settled.

`App\Billing\Payments\Gateways\GatewayDriver` is the only seam to money. Adding a gateway = one driver class + one
line in `billing.payments.drivers`; nothing else changes. Having no gateway is a normal state: billing runs on the
merchant's reports. See [features/payment-gateways.md](features/payment-gateways.md).

### 2.4 Activation (first invoice)
- `payment_behavior=default_incomplete` (default): subscription is `incomplete` until its first invoice is paid
  (reported via API or provider). Unpaid after 23h → `incomplete_expired`, invoice voided.
- `payment_behavior=allow_incomplete`: subscription is `active` immediately; the first invoice follows the
  normal renewal/dunning rules.
- Trials: `trialing` with a $0 invoice; first paid invoice at trial end.
- `pending_if_incomplete` for updates: see [features/pricing-tax-pending.md](features/pricing-tax-pending.md).

### 2.5 Renewal, grace window and dunning (the merchant reports payments)
At `current_period_end` the engine:
1. Rolls the period, creates + finalizes the renewal invoice (licensed in advance, metered in arrears,
   pending prorations, discounts, tax, customer balance).
2. Keeps the subscription `active` for a **grace window** (`renewal_grace_hours`, default 24).
3. Emits `invoice.payment_requested` immediately and re-emits it every `payment_request_interval_hours`
   (default 6) while the invoice is open (each with `attempt` number and `next_request_at`).
4. If the invoice is still unpaid when the grace window ends → subscription `past_due`
   (`customer.subscription.updated`, `invoice.overdue`).
5. Keeps requesting on the dunning schedule (`dunning_retry_days`, default `[1, 3, 5, 7]` after grace).
6. After `dunning_max_days` (default 14) → final action per account setting: `cancel` | `unpaid` | `keep_past_due`,
   and optionally mark the invoice `uncollectible`.
7. A payment report at any point → invoice `paid`, subscription back to `active` if nothing else is overdue.

All of these are per-account billing settings (dashboard + `GET/POST /v1/billing_settings`), defaulting to the
values in `config/billing.php`. A `billing.dunning_policy` on the subscription, else on its customer, replaces the
whole schedule (`DunningPolicies::settingsFor()`; never read `BillingSettings::current()` for collection values).
`access_cutoff_days` (optional) sets `access_suspended_at` on a `past_due` subscription that many days after dunning
starts: entitlements end, status and requests do not; recovery clears it. See [decisions/0005](decisions/0005-collection-schedule-per-customer.md).

### 2.6 Outbound webhook security (nobody can hijack or mis-route events)
1. **Signing**: `Billing-Signature: t=<ts>,v1=<hmac_sha256("<ts>.<body>", whsec)>`; receivers reject when
   `|now - t| > 300s`. Event ids are unique so receivers can dedupe.
2. **Secret rotation**: `POST /v1/webhook_endpoints/{id}/rotate_secret` with an overlap window (default 24h) during
   which both signatures (`v1=old,v1=new`) are sent.
3. **Tenant + mode isolation**: endpoints and events are account+livemode scoped; the delivery job re-asserts
   `event.account_id === endpoint.account_id && event.livemode === endpoint.livemode` before sending (defense in
   depth) and refuses otherwise.
4. **SSRF / hijack protection**: live endpoints must be `https`; at delivery time resolve DNS, reject private,
   loopback, link-local, CGNAT, multicast and reserved ranges (IPv4 + IPv6), pin the resolved IP for the request,
   never follow redirects, 10s timeout, cap stored response size.
5. **Endpoint ownership**: creating/updating endpoints needs `webhook_endpoints:write`; every change is in the
   audit log; changing an endpoint URL re-generates its secret; disabled endpoints get nothing.
6. **Delivery**: retries with exponential backoff for up to 3 days; endpoint auto-disabled after 3 days of
   continuous failures (event `webhook_endpoint.disabled`); delivery attempts listed in API + dashboard;
   manual resend.
7. **Inbound** provider callbacks: HMAC + timestamp tolerance + replay protection (processed callback ids stored)
   + optional IP allowlist per provider.
8. Ship a tiny verification helper/snippet (PHP + Node) in `docs/webhooks.md`.

## 3. Feature inventory (Stripe Billing parity minus money movement)

Priority: **P0** = must ship in this run, **P1** = should ship, **P2** = stretch.

| # | Module | Scope | Pri |
|---|--------|-------|-----|
| M0 | Platform foundation | accounts, users, API keys (secret/restricted, test/live), BillingContext + global scope, auth middleware, idempotency, error rendering, pagination, expand, request ids + request log, route auto-loading | P0 |
| M1 | Customers | CRUD, delete, search by email/external_id, address, `invoice_settings`, balance + `customer_balance_transactions` API | P0 |
| M2 | Catalog | products CRUD/archive; prices (one_time/recurring, licensed/metered, `billing_scheme` per_unit/tiered with graduated/volume tiers, `transform_quantity`, `lookup_key`, archive); tax rates (inclusive/exclusive) | P0 |
| M3 | Discounts | coupons (percent/amount, once/repeating/forever, `applies_to.products`, max_redemptions, redeem_by), promotion codes (customer-facing code, restrictions: first_time_transaction, minimum_amount, expires_at, max_redemptions, customer), discounts on customer and subscription, delete discount | P0 |
| M4 | Invoices | invoice lifecycle (draft→open→paid/void/uncollectible), one-off invoice items, manual invoices, finalize/pay/void/mark_uncollectible/send, `upcoming`/`create_preview`, tax application, numbering per account, hosted invoice page + PDF | P0 |
| M5 | Credit notes | create (pre/post payment), lines, reason, credit to customer balance or "refund_reference", void | P1 |
| M6 | Subscriptions | create/retrieve/list/update/cancel; items CRUD; prorations (`proration_behavior`, `proration_date`); `billing_cycle_anchor=now|unchanged`; `cancel_at`, `cancel_at_period_end`; `pause_collection` (keep_as_draft/mark_uncollectible/void) + resume; trials (`trial_end=now`, `trial_settings.end_behavior`); `payment_behavior`; `days_until_due`; metadata | P0 |
| M7 | Subscription schedules | phases (items, coupon, trial, iterations/end_date), `end_behavior` release/cancel, release/cancel endpoints, engine executes phase transitions | P1 |
| M8 | Usage-based billing | billing meters (`event_name`, aggregation sum/count/last, customer mapping), meter events API (idempotent `identifier`), meter event summaries, metered prices linked to meters; legacy usage_records kept | P0 |
| M9 | Renewal & dunning | engine (period roll, renewal invoices, trial end, cancel at period end, schedules hook), grace window, payment requests, past_due, retry schedule, final action, incomplete expiry, payment report API (`pay`, `payment_failed`), billing settings | P0 |
| M10 | Payments | `payments` objects, provider drivers (external redirect gateway + fake), inbound signed callbacks with replay protection, refunds recorded as references | P0 |
| M11 | Events & webhooks | event catalog, events API (list/retrieve, filter by type/created), endpoints CRUD, signing, rotation, SSRF guard, tenant assertion, retries/backoff/auto-disable, delivery attempts API, resend, test event | P0 |
| M12 | Test clocks | test-mode clocks attached to customers; `advance` runs the engine for those customers at the frozen time | P1 |
| M13 | Checkout & customer portal | checkout sessions (mode=subscription, success/cancel urls, hosted page → provider redirect), billing portal sessions (view invoices, pay open invoice, cancel, switch price per account portal config) | P1 |
| M14 | Dashboard | auth, account switcher, test/live toggle, overview (MRR, ARR, active subs, new/churned, past_due, revenue last 30d), customers, products/prices, coupons/promo codes, subscriptions (actions: cancel, pause, change items), invoices/credit notes (actions: finalize, mark paid, void), meters, events, webhooks (+deliveries, resend, rotate), API keys, billing settings, request logs, audit log | P0 |
| M15 | Notifications | customer emails (invoice finalized, payment requested, payment failed, trial ending in 3 days, subscription canceled) — toggle per account; `customer.subscription.trial_will_end` event | P2 |
| M16 | Hardening & docs | security review (tenancy, webhooks, auth), rate limiting per key, end-to-end scenario test, `docs/api.md`, `docs/webhooks.md`, README with run instructions | P0 |

Later modules, each with its own guide in `docs/features/`: entitlements, payment methods, reports, quotes, payment
links and pricing tables, credit grants and billing thresholds, currency options / automatic tax / pending updates,
self-service onboarding and the platform console, Persian localization, and the PHP SDK (`sdk/php`). A new `/v1`
route needs a matching SDK method and a line in `sdk/php/tests/Support/RouteManifest.php` (route parity test).

## 4. Event catalog (initial)

customer.created/updated/deleted · product.* · price.* · coupon.* · promotion_code.* ·
customer.discount.created/deleted · customer.subscription.created/updated/deleted/paused/resumed/trial_will_end ·
subscription_schedule.created/updated/released/canceled/completed ·
invoice.created/finalized/paid/payment_requested/payment_failed/overdue/voided/marked_uncollectible/upcoming ·
invoiceitem.created · credit_note.created/voided · payment.succeeded/failed/requires_action ·
billing.meter.created · test_helpers.test_clock.advanced · webhook_endpoint.disabled

## 5. Execution phases

1. **Foundation (M0)**: one agent, then review. Finish the existing skeleton (controllers, routes, middleware),
   introduce tenancy and keys, make the current services pass a small scenario suite.
2. **Research**: per-module spec notes in `docs/specs/` from Stripe's docs (object shape, params, state machine,
   edge cases, what we deliberately skip).
3. **Wave A (independent)**: M1, M2, M3, M8, M11, M10.
4. **Wave B (core, strict file ownership)**: M4 (+M5), M6, M9. Then integration.
5. **Wave C**: M7, M12, M13.
6. **Dashboard (M14)**: foundation agent installs Filament + auth + context switching, then resource builders in
   parallel, then metrics.
7. **Hardening (M16)** + M15 if time allows: security review with independent reviewers, fix, docs.

Each wave ends with an integration agent that runs the full suite, fixes breakage, and commits a local checkpoint.

## 6. Dashboard foundation (M14) - implementation notes

- **Stack choice**: Filament `^5.11` (Livewire 4) is compatible with Laravel 13, so the Livewire/Blade fallback is not used. Panel id `dashboard`, path `/dashboard`
  (`app/Providers/DashboardPanelProvider.php`). Resources/pages/widgets are auto-discovered from `app/Filament/{Resources,Pages,Widgets}`; each
  builder owns `app/Filament/Resources/<Name>/`. Use `App\Filament\Support\NavGroups` constants for `$navigationGroup`
  (Overview, Customers, Product catalog, Billing, Developers, Settings).
- **Context**: `DashboardContext` (panel auth middleware, Livewire-persistent) activates `BillingContext` from the user's `current_account_id`
  (fallback: home account) and `dashboard_livemode`. The topbar switcher posts to `dashboard/context/{mode,account}`. Never call
  `withoutGlobalScopes()` in resources: every tenant model is already scoped by the context. `ApiKey` and `RequestLog` are not scoped; filter them manually.
- **Accounts/roles**: `users.account_id` + `users.role` is the home membership; extra memberships live in `account_user(role)`. `User::roleIn($accountId)`.
  Gates: `billing.write` (owner, admin), `developers.write` (+developer), `settings.write` (owner, admin), `account.manage` (owner). Add
  `App\Filament\Concerns\AuthorizesByRole` to a Resource (override `writeAbility()` for non-billing resources) and guard custom actions with
  `->visible(fn () => Gate::allows('billing.write'))`.
- **Audit**: `AuditLogger` records every created/updated/deleted tenant model during a dashboard request automatically (user, ip, before/after, secrets
  stripped; derived rows such as events and webhook deliveries are skipped). Call `AuditLogger::record('thing.action', $model, $before, $after)` for
  semantic actions. Viewer: Settings > Audit log.
- **API keys** (Developers): create shows the full key once in a modal, roll (old key expires immediately/1h/24h/7d), revoke.
- Setup: `php artisan filament:upgrade` publishes Filament assets (ignored by git; also runs on `composer install`).
