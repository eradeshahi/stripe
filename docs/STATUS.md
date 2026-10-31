# Project status

For the product owner. Snapshot after round 7 (2026-10-31). Architecture and rules: [PLAN.md](PLAN.md).
Merchant integration: [integration-guide.md](integration-guide.md). API: [api.md](api.md), [openapi.yaml](openapi.yaml).

## What the platform does

A Stripe Billing-style subscription platform that **never moves money**. It owns the catalog, subscriptions,
invoices, discounts, usage, renewals and dunning, tells the merchant when to charge (`invoice.payment_requested`)
and records the result the merchant (or a payment provider's signed callback) reports back. 141 `/v1` routes, all
described in the generated OpenAPI 3.1 spec, plus a Filament dashboard at `/dashboard`.

| Module | API | Dashboard |
|---|---|---|
| Platform: accounts, test/live mode, secret and restricted keys with scopes, idempotency, expand, pagination, request ids, rate limits | yes | API keys, request logs, audit log, team (roles owner/admin/developer/viewer), account settings |
| Customers: CRUD, search, addresses, tax ids, balance and balance transactions, customer emails | yes | yes |
| Catalog: products, prices (one-time/recurring, licensed/metered, per-unit/tiered graduated/volume, transform_quantity, lookup keys), tax rates (inclusive/exclusive) | yes | yes |
| Discounts: coupons, promotion codes with restrictions, discounts on customers/subscriptions/invoices/items | yes | yes |
| Invoices: draft/open/paid/void/uncollectible, invoice items, line editing, numbering, upcoming and create_preview, hosted page and PDF, send | yes | yes, including draft editing |
| Credit notes: pre/post payment, lines, credit to balance or refund reference, preview, void | yes | yes |
| Subscriptions: items, prorations, anchors, trials, cancel_at / at period end, pause_collection and resume, payment_behavior, search | yes | yes (create, change items, cancel, pause, resume) |
| Subscription schedules: phases, iterations, end_behavior, release/cancel | yes | yes |
| Usage billing: billing meters (sum/count/last), meter events, summaries, legacy usage records | yes | meters |
| Renewal and dunning: engine, grace window, payment requests, past_due, retry days, final action, incomplete expiry, billing settings | yes | billing settings |
| Payments: payment objects, provider drivers (external redirect gateway, fake), signed callbacks, refunds as references, invoice_payments | yes | yes |
| Events and webhooks: event catalog, endpoints, signing, rotation, SSRF guard, retries, auto-disable, deliveries, resend, test event | yes | yes (deliveries, resend, rotate, reveal secret audited) |
| Test clocks | yes | yes |
| Checkout sessions and customer portal (hosted pages, portal configurations) | yes | yes |
| Notifications: customer emails, toggles per account | settings | yes |
| Dashboard overview: MRR, ARR, active/new/churned, past_due, revenue; developers overview | - | yes |

## The three core requirements

**A. A subscription only becomes active through the API (its first invoice is settled).**
`payment_behavior=default_incomplete` (default) keeps it `incomplete` until the first invoice is paid by a
`POST /v1/invoices/{id}/pay` report, a signed provider callback, a credit note that zeroes it, or a zero-amount
invoice. Unpaid after 23h it becomes `incomplete_expired` and the invoice is voided. Partial payments keep it
incomplete; voiding the first invoice does not activate it, and neither does settling another invoice attached to it.
Code: `app/Billing/Services/InvoiceService.php` (`recordPayment`, `void`), `app/Billing/Services/SubscriptionLifecycle.php`
(`recover`), `app/Billing/Services/DunningService.php` (`expireIncomplete`),
`app/Http/Controllers/Api/V1/InvoicesController.php` (`pay`, `paymentFailed`). Tests: `tests/Feature/Subscriptions`.
Verified scenarios (round 7, live on MySQL with a queue worker and a webhook receiver):
- `default_incomplete` gets `invoice.payment_requested` (phase `incomplete`) at 0/6/12/18h, is still `incomplete` at
  22:59 and becomes `incomplete_expired` at 23h with its first invoice voided.
- Paying the first invoice via `/pay`, or a credit note zeroing it, activates it; `paid_at` is clock time.
- Voiding the first invoice, a partial payment plus a partial credit note, or a `stolen_card` failure keep it incomplete.
- `allow_incomplete` is active at once, gets grace requests, goes `past_due` at 24h and back to `active` when paid.

**B. On renewal, wait about a day, then past_due, while sending charge requests.**
At `current_period_end` the engine creates and finalizes the renewal invoice. The subscription stays `active` for
`renewal_grace_hours` (24) counted from `current_period_end`, even when the scheduler ran late.
`invoice.payment_requested` goes out at once and every 6h during grace, then the subscription becomes `past_due`
(`invoice.overdue`), requests continue on dunning days 1, 3, 5, 7 after grace and the final action (`cancel`,
`unpaid` or `keep_past_due`, optionally `uncollectible`) applies at day 14. `unpaid` stops requests on the
subscription's open invoices and holds new renewals as drafts (`held_at`) until it recovers. A payment report, or a
manual void or write-off of the overdue invoice, returns it to `active` when nothing else is overdue. The customer's
`delinquent` flag follows overdue invoices and payments. All values are per-account billing settings.
Code: `app/Billing/Services/BillingEngine.php` (`roll`, `requestPayment`), `app/Billing/Services/DunningService.php`
(`process`, `start`, `startLate`, `escalate`, `giveUp`), `routes/console.php` (`billing:advance` every minute).
Tests: `tests/Feature/Renewal`, `tests/Feature/Probe/RenewalProbeTest.php`, `tests/Feature/Probe/CoreHeldProbeTest.php`.
Verified scenarios (round 7, on test clocks and with simulated engine downtime):
- Renewal emits `invoice.created`, `invoice.finalized`, the period roll, then request attempt 1 (phase `grace`,
  `deadline_at` +24h); attempts 2-4 at 6/12/18h; `past_due` and `invoice.overdue` at 24h; dunning attempts 5-8 on
  days 1/3/5/7; nothing at day 14 minus 1 minute; the final action at day 14.
- `cancel` ends it with reason `payment_failed`; `unpaid` holds later renewals as drafts and releases them in order
  when the overdue invoice is paid, voided or written off; `keep_past_due` keeps renewing and requesting.
- Downtime of 1 minute, 3 days (at renewal and mid-grace) and 20 days, and a 20-day single clock jump, keep the
  deadlines anchored at `current_period_end` and count skipped attempts.
- Weekly prices with consecutive unpaid renewals, metered renewals with late usage, `send_invoice` due dates,
  `pause_collection` void/mark_uncollectible and settings changed mid-grace behave as documented.

**C. Nobody can hijack or mis-route webhooks.**
Events take account and mode from the object they describe; subscribers are matched on account + mode; the delivery
job re-checks delivery, event and endpoint share account and mode (`tenant_mismatch` otherwise). Payloads are signed
(`Billing-Signature`, HMAC-SHA256, 300s tolerance) with rotation overlap. Destinations are resolved at every delivery,
private/reserved IPv4/IPv6 ranges (incl. mapped, NAT64, 6to4) are refused, the request is pinned to the validated IP
over cURL, redirects and proxies are never used, live mode needs HTTPS. Changing a URL issues a new secret; secrets
are encrypted at rest and never returned by the API again. Endpoint writes need `webhook_endpoints:write`; every
change is audited. Inbound provider callbacks are HMAC-signed with replay protection.
Code: `app/Billing/Services/EventRecorder.php`, `app/Billing/Jobs/DeliverWebhook.php`,
`app/Billing/Support/WebhookUrlGuard.php`, `app/Billing/Support/SafeWebhookTransport.php`,
`app/Billing/Services/WebhookSigner.php`, `app/Billing/Services/WebhookEndpointService.php`,
`app/Billing/Payments/CallbackGuard.php`. Tests: `tests/Feature/Webhooks`, `tests/Feature/Probe/WebhookSecurityProbeTest.php`.
Verified scenarios (round 7, real deliveries to a local receiver):
- Over 800 deliveries carried a valid `Billing-Signature` (checked with the documented PHP sample); retries carry a
  rising `Billing-Delivery-Attempt` and a fresh timestamp; rotation with a 24h overlap signs with both secrets, with 0h only the new one.
- Secrets never appear in API responses, events, logs or any table in plaintext; a URL change issues a new secret.
- Restricted keys, other accounts and the other mode get 403/404 on every endpoint, delivery and event write.
- Live save refuses localtest.me, nip.io metadata names, loopback in hex/IPv6, `http://` and port 22; delivery is
  pinned through cURL (`CURLOPT_RESOLVE`); redirects are not followed; slow receivers time out at 10s; a large `2xx`
  body counts as delivered; failing endpoints are disabled after 72h and only the account's other endpoint is told.

## How it was verified

- **Automated suite** (round 7): 414 tests, 3115 assertions on SQLite (412 passed, 2 skipped); the same suite on
  MySQL 8.4 (`phpunit.mysql.xml`): 414 tests, 410 passed, 4 skipped (SQLite-only query-plan checks), on a freshly
  created `utf8mb4_unicode_ci` database. The OpenAPI spec is checked against the code (`docs:openapi --check`).
- **Probe rounds**: each round, agents attacked one area at a time, wrote failing probe tests
  (`tests/Feature/Probe`, 25 files, 123 tests kept as regression tests) and the bugs were fixed.

| Round | Probe areas | Probe tests | Bugs fixed |
|---|---|---|---|
| 2 | API fuzzing, dashboard, engine scale, money math, payments, renewal, webhook security | 35 | 25, plus timestamp bounds; then production readiness and MySQL 8.4 verification |
| 3 | combos, concurrency, dashboard security, hosted pages, notifications/credit, schedules | 27 | 25, plus pause_collection on deferred drafts |
| 4 | catalog/keys, checkout/portal, currencies, events/webhooks, fresh setup/docs | 32 | about 30 (4 of them documentation) |
| 5 | leftovers and an adversarial review of A/B/C | - | 12 (overflow guard, 3 missing invoiceitem events, provider failures on the invoice, invoice list N+1, OpenAPI bounds, hosted link expiry on test-clock time, grace anchored at renewal, voiding the first invoice activated the subscription, webhook IP pinning without cURL, API key manager re-authorization) and 3 doc corrections |
| 6 | metrics, crash robustness, API security, subscription update parity | 19 | 19 (MRR discount stacking, item and stacked discounts in MRR and its history, churn denominator, invoice-only currencies; per-object isolation of incomplete expiry and deferred drafts, atomic event writes, recoverable stuck test clocks; gateway endpoint leak, Request-Id on unrouted errors; resume re-billing a paid period, credits at pre-update discounts, keeping a discount by id, `add_invoice_items` on update, stale cancellation details, cancel deleting merchant items) |
| 7 | core requirements A/B/C regression: renewal, webhooks, held invoices | 10 | 10 (a manual invoice activating an incomplete subscription, meter events ignoring test clock time; large `2xx` bodies counted as failed deliveries, bare `/v1` errors without the API envelope; paused subscriptions moved to `unpaid`, held drafts not distinguishable from `keep_as_draft` drafts nor released when `pause_collection` ends, a manual write-off not recovering the subscription, `unpaid` still requesting payment on other open invoices, `customer.delinquent` never set) |

## Known limitations and decisions for the owner

- **Unknown referenced ids**: some return `400 resource_missing` with `param` (generic reference checks, Stripe's
  behaviour), others `404 resource_missing` (e.g. unknown coupon or promotion code, customer in checkout). Pick one; 400
  matches Stripe.
- **Dunning during pause_collection**: pausing holds new renewal invoices, but invoices that were already open keep
  their requests and dunning (as in Stripe). Decide whether a pause should also stop them.
- **Dashboard password reset**: there is no self-service "forgot password". The owner re-issues access from Team and
  members change their password on the profile page. Needs a mailer-backed reset flow if wanted.
- **aggregate_usage** on legacy metered prices is not supported (meters cover sum/count/last); `max` is not offered.
- **Amount cap**: single amounts, invoice totals and customer balances above 10^15 minor units are refused (400).
- **Metered renewals** wait one hour for late meter events, so their grace window starts at finalization, not at
  `current_period_end`; after scheduler downtime that start is late too.
- **Test clocks** left `advancing` by a killed request can be advanced again (to at least the interrupted target)
  or deleted after 15 minutes; until then they stay locked.
- **Keeping discounts by id** (`discounts[][discount]=di_...`) works for subscription-level discounts only, not for
  `items[].discounts[]`. MRR history replays subscription and item discounts but not customer-level ones.
- **`unpaid` subscriptions** get no automatic requests on any open invoice (manual `request_payment` still works).
  An invoice that was still in grace is held and does not block recovery: once the overdue invoices are paid the
  subscription recovers and that invoice's collection resumes (escalating to `past_due` if its grace has passed). With
  `pause_collection=void` or `mark_uncollectible` set while `unpaid`, renewals are held as drafts (released when the
  pause ends) rather than voided or written off.
- **A `/payment_failed` report during grace** makes the subscription `past_due` at once (documented, by design).
- **Restricted keys** need read scope on every resource they `expand[]` (403 otherwise). Objects Stripe always embeds
  (a subscription item's price, a discount's coupon) are returned with the parent, as in Stripe.
- Out of scope for v1: Stripe Tax, `pending_if_incomplete`, multi-currency balances, `currency_options`, billing
  thresholds and credit grants.

## Next steps to production

1. **CI on the production database**: run `phpunit.mysql.xml` (and a Postgres variant, not yet exercised) on every
   change, plus `docs:openapi --check` and Pint.
2. **Queue supervisor**: separate `webhooks` and `default` workers (config in README), `queue:restart` on deploy.
3. **Cron**: `schedule:run` every minute on each server (`onOneServer` keeps jobs single); monitor `/health` and
   `billing:health`, alert if `billing:advance` stops (it drives renewals and dunning).
4. **Proxies and TLS**: set `TRUSTED_PROXIES`, serve hosted pages and callbacks only over HTTPS.
5. **Shared cache** (`CACHE_STORE=database` or redis) for locks, rate limits and idempotency across servers.
6. **APP_KEY**: back it up; it encrypts webhook secrets and idempotent responses. Rotate with `APP_PREVIOUS_KEYS`.
7. Require `ext-curl` and `ext-bcmath` in `composer.json` (both are used at run time) and configure a real mailer.
8. Wire the real payment provider driver and its callback secrets; load-test the engine with production volumes.
