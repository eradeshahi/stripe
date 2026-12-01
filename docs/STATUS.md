# Project status

For the product owner. Snapshot after round 17 (2026-11-08): the Mellat, Parsian and Pasargad drivers, Zarinpal refunds through its API (optional access token), PayPal vault for off-session renewals, payment link shipping address and terms consent, item tax rates, pricing table colors, per-price text and trials, `aggregate_usage`, item discount ids, customer discounts in MRR history and the country clean-up command are merged. Round 16: credit note `refunds[]` must name a pending or succeeded refund of this invoice's money and the issued notes never claim more of one refund than its amount, refunds carry `issued_via` (gateway, mirrored, recorded) so only refunds Stripe or PayPal issued or reported are locked to their webhooks, revenue counts customer balance credit from credit notes once (when a later invoice consumes it), a gateway payment the merchant reported for less under its reference has the difference flagged (`provider_details.over_collected_amount`) until refunded, such a payment is no longer canceled when the invoice is paid but looked up and settled as the same money, and every country input is checked against ISO 3166-1 and stored uppercase (dashboard country selects with English or Persian names), merged on top of round 15. Round 15: a succeeded refund of a record-only gateway can be reversed by hand (API and dashboard; Stripe and PayPal refunds only by their webhooks), a credit note naming a reversed refund turns that share into customer balance credit, a gateway payment the merchant already reported under its provider reference is no longer flagged `requires_refund`, revenue counts only refunds of money in the invoice payment ledger, raising the limit of an exhausted payment link re-checks the gateway (with a dashboard "Change limit" action and a MySQL race test of the limit), and the account page keeps following the configured default currency until one is chosen and checks the country against ISO 3166-1, merged on top of round 14. Round 14: gateway refunds reported failed after succeeding are reversed, money billing does not keep is flagged (`requires_refund_at`) until refunded and kept amount mismatches can be refunded, the remaining gateway becomes the default when the default is deleted, payment links gained completed-session limits, an inactive message, custom text, phone collection and estimated tax, and a hosted credit note page, `GET /v1/account` with `account.updated` and Persian templates for the remaining exception messages are merged on top of round 13. Round 13: gateway reconciliation (`billing:payments:reconcile`, abandoned payments, kept amount mismatches with `payment.requires_refund`), Stripe and PayPal dashboard refunds mirrored from webhooks, gateway management gaps (default-flag events, dashboard credential removal, payment link re-checks) and translated interpolated exceptions plus platform MRR from snapshots are merged on top of round 12. Round 12: payment gateways (pluggable drivers, merchant connections, Zarinpal, SEP, Stripe and PayPal drivers; billing works with no gateway) are merged on top of round 11. Round 11: the group A branches (concurrency tests, platform and pending-update edges, quote locking, credits in previews and credit notes, multi-currency entry points, Persian UI) and the round 11 branches (more MySQL races, flat credit note credit shares, quotes with archived prices, tax on one-time checkout, Persian for signed-out pages) are merged. Architecture and rules: [PLAN.md](PLAN.md).
Merchant integration: [integration-guide.md](integration-guide.md). API: [api.md](api.md), [openapi.yaml](openapi.yaml).

## What the platform does

A Stripe Billing-style subscription platform that **never moves money**. It owns the catalog, subscriptions,
invoices, discounts, usage, renewals and dunning, tells the merchant when to charge (`invoice.payment_requested`)
and records the result the merchant (or a payment provider's signed callback) reports back. 200 `/v1` routes, all
described in the generated OpenAPI 3.1 spec, plus a Filament dashboard at `/dashboard`.

| Module | API | Dashboard |
|---|---|---|
| Platform: accounts (`GET /v1/account`, `account.updated`), test/live mode, secret and restricted keys with scopes, idempotency, expand, pagination, request ids, rate limits | yes | API keys, request logs, audit log, team (roles owner/admin/developer/viewer, email invitations), account settings, per-user security page |
| Customers: CRUD, search, addresses (ISO 3166-1 countries, stored uppercase), tax ids, balance and balance transactions, customer emails | yes | yes (country select) |
| Catalog: products, prices (one-time/recurring, licensed/metered, per-unit/tiered graduated/volume, transform_quantity, lookup keys), tax rates (inclusive/exclusive) | yes | yes |
| Discounts: coupons, promotion codes with restrictions, discounts on customers/subscriptions/invoices/items | yes | yes |
| Invoices: draft/open/paid/void/uncollectible, invoice items, line editing, numbering, upcoming and create_preview, hosted page and PDF, send | yes | yes, including draft editing |
| Credit notes: pre/post payment, lines, credit to balance or refund reference, `refunds[]` checked against the invoice's recorded refunds, preview, void, hosted page and PDF | yes | yes |
| Subscriptions: items, prorations, anchors, trials, cancel_at / at period end, pause (full freeze, credit for unused time, new period at resume, scheduled resume), pause_collection, payment_behavior, search | yes | yes (create, change items, cancel, pause with credit preview, resume) |
| Subscription schedules: phases, iterations, end_behavior, release/cancel | yes | yes |
| Usage billing: billing meters (sum/count/last), meter events, summaries, legacy usage records (`aggregate_usage` sum, max, last_during_period, last_ever) | yes | meters, price aggregation |
| Renewal and dunning: engine, grace window, payment requests, past_due, retry days, final action, incomplete expiry, billing settings | yes | billing settings |
| Payments: payment objects, refunds as references or issued at the gateway, invoice_payments; [payment gateways](features/payment-gateways.md): merchant connections (`pgw_`) to pluggable drivers (GatewayDriver contract, server-side return verification, driver-signed webhooks, POST redirects), platform providers (external, fake) as fallback, billing unchanged with no gateway; drivers: Zarinpal, Saman/SEP (Iran, rial/toman), Stripe, PayPal, written against faked responses, sandbox checks pending; reconciliation of open gateway payments every 10 minutes, including payments the merchant reported under their own reference; refunds marked `issued_via` (gateway, mirrored, recorded), merchant-recorded ones stay editable on every gateway; a report under the gateway reference for less than it collected flags the difference; Stripe and PayPal dashboard refunds mirrored, and reversed when the gateway later reports them failed; succeeded refunds of record-only gateways reversed by hand (API, dashboard "Reverse refund"), credit notes naming a reversed, failed or canceled refund credit the customer balance; money billing does not keep flagged (`requires_refund_at`, list filter) until refunded | yes | yes (Settings > Payment gateways) |
| Events and webhooks: event catalog, endpoints, signing, rotation, SSRF guard, retries, auto-disable, deliveries, resend, test event | yes | yes (deliveries, resend, rotate, reveal secret audited) |
| Test clocks | yes | yes |
| Checkout sessions and customer portal (hosted pages, portal configurations) | yes | yes |
| Notifications: customer emails, toggles per account; opt-in like Stripe: upcoming renewal reminders (3/7/15/30 days before, once per period, replayed by test clocks), expiring card reminders (daily, once per card and expiry, for the card a live subscription is charged to) and refund receipts (succeeded refunds only, once per refund), with single-use 7-day portal links; `invoice.paid` stays the payment receipt | settings (`customer_emails`, `renewal_reminder_days`) | yes |
| Dashboard overview: MRR, ARR, active/new/churned, past_due, revenue (cached snapshot); developers overview | - | yes |
| [Entitlements](features/entitlements.md): features, product features, active entitlements per customer | yes | yes |
| [Payment methods](features/payment-methods.md): saved provider tokens, attach/detach, defaults, off-session charges | yes | yes (customer page, portal) |
| [Reports and exports](features/reports.md): report runs (MRR, revenue, subscriptions, failed payments) as CSV, dashboard exports | yes | yes |
| [Quotes](features/quotes.md): drafts, finalize, hosted accept page and PDF, revisions, expiry | yes | yes |
| [Payment links and pricing tables](features/payment-links.md): public links (subscription or one-time) that open Checkout, completed-session limits, inactive message, custom text, phone collection, shipping address and terms of service consent, item tax rates, estimated tax in open sessions (automatic and manual rates), embeddable pricing tables with custom colors and per-price button text and trials, multi-currency | yes | yes (including "Change limit") |
| [Credits and thresholds](features/credits-thresholds.md): credit grants applied before tax, credit balance, billing thresholds | yes | yes |
| [Currencies, tax, pending updates](features/pricing-tax-pending.md): currency_options, automatic tax (settings, registrations, rules), `pending_if_incomplete` | yes | yes |
| [Self-service onboarding and platform admin](features/onboarding-admin.md): signup, live access review, suspension, `/platform` console | 403 codes | yes |
| [Branding](features/branding.md): account icon, logo, brand and accent colors on hosted pages, PDFs, pricing tables and customer emails; `settings.branding` on `GET /v1/account` | read | yes (Settings > Account) |
| [Sandbox](features/sandbox.md): test mode as each account's safe sandbox (payments simulated with test cards or sent to a gateway's official sandbox, never a live gateway; customer emails only to the team), its data deleted on a schedule (platform default `SANDBOX_RESET`, account choice in Settings), setup kept, future tables covered from the schema | `GET /v1/account` `sandbox` | yes (Settings > Sandbox, reset now, test-mode notice) |
| [Persian localization](features/persian.md): fa/RTL dashboard, hosted pages and emails, Jalali dates, rial/toman display | - | yes |
| [PHP SDK](features/sdk-php.md) (`sdk/php`): every `/v1` route, retries, idempotency, webhook verification | - | - |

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
change is audited. Inbound provider callbacks are HMAC-signed with replay protection. Merchant gateway webhooks
(`/webhooks/gateways/{pgw_id}`) are authenticated by the driver with that connection's own credentials, replays are
ignored through the same ledger, and they only reach payments of that connection in its own mode.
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

- **Automated suite** (round 17, after merging the engine-gaps, payment link and pricing table options, PayPal vault
  and Iranian bank gateway branches): 934 tests, 8743 assertions on SQLite (916 passed, 18 skipped); the same suite on
  MySQL 8.4 (`phpunit.mysql.xml`): 934 tests, 930 passed, 4 skipped, 9224 assertions. Skips are the
  SQLite-only query-plan checks on MySQL, and on SQLite the MySQL-only collation throttle test and the fifteen concurrency
  tests (real parallel processes, MySQL only). The SDK has its own unit suite
  (`vendor/bin/phpunit -c sdk/php/phpunit.xml`, 251 tests), and a route parity test keeps it in step with `/v1`.
  The OpenAPI spec is checked against the code (`docs:openapi --check`). CI runs all of it, plus PostgreSQL 16, on
  every push to `main` (GitLab, all green since `a4b67f1`).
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
| 8 | pause semantics, dashboard security, API error consistency, platform (CI, Postgres, SQLite), 20k-subscription load test; adversarial reviews of pause and auth | 31 pause + 36 security + platform/shard tests | pause review: 7 (cancel_at_period_end ending a resumed period early, cancel_at and pause credits overlapping, repeating coupons running down while paused, schedule phases skipped after resume, no new trial notice, backdated `ended_at`, month-end anchors treated as stub periods); auth review: 7 (clickjacking, plaintext token URLs on the queue, throttle bypass with MySQL collation variants, unconfirmed 2FA downgrade and owner unlock, invitations outliving the inviter's ownership, Host-header email-change links); load test: 7 hotspots (see below) |
| 12 | review of the payment gateway core and the Zarinpal, SEP, Stripe and PayPal drivers before merging | 1 new, 2 extended | 4 (a customer who paid a superseded attempt saw it canceled while the money was taken, Stripe and PayPal refund idempotency keys ignoring pending refunds so a second equal refund was silently not issued, PayPal failing a mismatched capture even when its refund was refused, credentials kept out of stack traces) |
| 13 | review of reconciliation, kept amount mismatches, mirrored gateway refunds, gateway management and translated exceptions before merging | 2 extended | 2 (mirrored refunds refused for exceeding the refundable amount vanished without a trace because `BillingException` is never reported, and the driver's own mismatch refunds were reported as errors; reactivating a pay-now payment link skipped the gateway check) |
| 14 | review of refund reversals, kept mismatch refunds, default gateway promotion, payment link options, the hosted credit note page, the account resource and the remaining Persian templates before merging | 1 extended | 2 (a refund Stripe or PayPal created already failed was not kept, so every retry reused its idempotency key and got the failed refund back; the re-flag check after a reversed refund missed payments that markPaid matched by reference), plus 2 `custom_text` messages that were still interpolated |
| 15 | review of manual refund reversal, credit notes of reversed refunds, same-money detection by provider reference, revenue of ledger money, the payment link limit re-check and race test, and the account currency and country edges before merging | 1 race test checked against a removed lock (it fails without the link row lock) | 0 code defects; a new test compared JSON `previous_attributes` key order, which MySQL reorders; the credit note refund status shown untranslated on the dashboard now uses Persian labels |
| 16 | review of credit note refund claims, the `issued_via` refund marker and its backfill, balance credit in revenue (worked example checked by hand), over-collection under the same reference, same-money reconciliation and the country check before merging | 1 new, 1 extended | 3 in the country check, all on existing data: automatic tax refused renewals of customers whose stored two-letter code is not in the list (`customer_tax_location_invalid` at finalization), a gateway billing country outside the list (Stripe's `XK`) dropped the saved payment method, and the dashboard customer form could not be saved for a customer stored with a lowercase code |

## Dashboard security

The dashboard (`/dashboard`) follows OWASP ASVS L2 / NIST 800-63B; full list and settings in the README section
"Dashboard security", code in `app/Security` and `app/Filament/Auth`, tests in `tests/Feature/Security`.

| Area | Enforced |
|---|---|
| Password reset | same answer and timing for unknown emails; throttled per email (silent) and IP; tokens hashed, single use, 30 minutes, replaced by a newer request or a password change; link built on `APP_URL`; signs out every session, rotates remember tokens, emails the user; never signs in, so 2FA is still asked |
| Passwords | 12-128 characters, common-password blocklist, not the email or name, HaveIBeenPwned check in production (`AUTH_PASSWORD_BREACH_CHECK`); current password needed to change password or email |
| Two-factor | TOTP + hashed single-use recovery codes; required for owners and admins (`DASHBOARD_MFA_REQUIRED_ROLES`) and optionally for every member (Settings > Account); disabling needs password + code |
| Sign-in | generic error; emails stored and matched lowercase on every driver; per email + IP throttle with doubling lockout, per IP throttle; account lock after 10 failures (password or 2FA) lifted by a single-use emailed link or an owner; no remember-me |
| Sessions | regenerated at sign-in and on account / live-mode switches; 30 minutes idle and 12 hours absolute (`DASHBOARD_IDLE_TIMEOUT`, `DASHBOARD_SESSION_LIFETIME`); ended server side on logout, password change and "log out other sessions"; secure cookies in production |
| Sensitive actions | password re-entry within 15 minutes for API keys, webhook endpoints and secrets, team changes, first live-mode switch per session, dunning final action, customer deletion; enforced in the services too |
| Team | single-use invitation links valid 72 hours, the invitee sets the password; `billing:account` owners must change the printed password and enroll 2FA at first sign-in |
| Alerts and audit | emails for new device (user agent + IP /24), password change, 2FA on/off, recovery code used, sessions revoked; sign-ins, failures, lockouts, locks, resets and 2FA changes in `security_events` and the audit log; a Security page per user (sessions, recent activity, devices) |

## Operations: CI, deployment, load test

- **CI**: the repository lives on GitLab (`https://gitlab.com/love4php/Subscription`, branch `main`), whose pipeline
  (`.gitlab-ci.yml`) runs the suite on SQLite, on MySQL 8.4 (`phpunit.mysql.xml`) and on PostgreSQL 16
  (`phpunit.pgsql.xml`), plus the SDK unit suite, `docs:openapi --check` and Pint, with JUnit reports in the
  pipeline's Tests tab. `.github/workflows/ci.yml` holds the same jobs for GitHub. The first Postgres runs found and
  fixed: `notifications.data` as text (Filament reads it as JSON; now `json` on Postgres), payment method and feature
  creates catching a duplicate without their own subtransaction (a unique violation aborts the surrounding Postgres
  transaction), and test assertions relying on row order. The test configs set `memory_limit=1G` (PHP's 128M default
  runs out on the dashboard tests).
- **Deployment samples** in `deploy/`: supervisor workers (`webhooks` and `default`), crontab, nginx (HTTPS, HSTS) and
  `deploy.sh` (install, migrate, caches, `queue:restart`). `composer.json` requires the PHP extensions used at run time.
- **Concurrency tests** (`tests/Feature/Concurrency`, skipped unless the connection is MySQL, so the MySQL CI job runs them):
  a pool of six PHP processes released together against a database of their own (`billing_conc_run`, created and
  migrated on first use, so the job's user needs CREATE DATABASE; never the suite's database) races team owner
  changes, platform decisions, duplicate payment reports and provider callbacks, a payment report against
  `billing:advance`, concurrent Idempotency-Key POSTs, invoice numbering and credit grant consumption, void against
  finalize of one draft, a dunning step against a payment report, a grant void or expiry against the invoice that
  consumes it, pause or resume against a renewal at period end, and parallel completions of a payment link against its
  `completed_sessions` limit (operations are staggered by a few milliseconds per
  round so both orders occur; the engine steps run as `renew`/`dun` worker operations on one row), then checks the
  committed rows. It found one real bug, credits spent twice between a renewal and a manual invoice (stale
  repeatable-read snapshot), now fixed; the other paths, including the four added later, held. A void racing a
  finalize of a draft may legitimately end void (finalized first, then voided) or leave the invoice open (the void
  saw a draft and was refused); both are checked for events and gap-free numbering. On a slow Windows box (4 s to boot the app) the class
  takes 40 to 120 s, plus a one-time 90 s migration; booting is the dominant cost, rounds are cheap.
- **SQLite for development** runs with WAL, a 5 s busy timeout and immediate transactions; a queue worker rolls back
  any transaction a job leaked. MySQL is still the recommended local database with a worker.
- **Load test** (MySQL 8.4, 20,000 subscriptions, details in [load-test.md](load-test.md)): one process renews at
  125-150 ms per subscription (commit-bound, ~78 queries), about 47 minutes for 20,000 due at once; with
  `BILLING_ENGINE_SHARDS=4` (`billing:advance --shard=K/N`) the renewal pass took 22 minutes (2.2x: the gap-free
  invoice counter serializes finalization), grace 8.7, escalation 5.6, dunning 5.4 and the final action 13 minutes;
  an idle pass over 20,000 subscriptions takes 0.5 s. Memory stays under 50 MB per process. Fixed on the way: a
  quadratic meter lookup, the test-clock scope subquery, the due-subscriptions query, missing status/type indexes
  (`/v1/events?type=` 3.1 s to 25 ms), list N+1 with `expand[]` and MetricsService memory (106-116 MB to 14-46 MB).

## Decisions taken

- **Unknown referenced ids** (Stripe parity): an unknown or cross-account/mode id sent as a body or query parameter
  is `400 resource_missing` with `param`, identical for unknown and foreign ids; an unknown id in the URL path is
  `404 resource_missing`.
- **Pausing**: `POST /pause` freezes the subscription and the collection of all its open invoices (no renewals,
  requests, dunning, notices, schedule steps or customer emails), credits the unused paid time
  (`proration_behavior=none` skips it) and `POST /resume` starts and invoices a new period at that moment;
  `pause_collection` also stops requests and dunning on already-open invoices (unlike Stripe). Frozen time is not
  counted: grace and dunning timelines, repeating coupons, schedule phases and a paused trial's end are shifted on
  resume. A failure reported with `/payment_failed` while paused is recorded but starts no dunning; on resume it
  counts as overdue (the subscription resumes `past_due`, dunning starts when the shifted grace ends).
- **Dashboard sign-in** (see "Dashboard security" above): NIST-style passwords (length + blocklist + breach check)
  instead of composition rules; "remember me" is off; a lock after repeated failures blocks new sign-ins but keeps
  existing sessions; a role change takes effect on the member's next request without signing them out; security
  events are copied to the audit log of both modes; signing in counts as a password confirmation for 15 minutes.

## Known limitations and open decisions for the owner

- **Pause credit after a void**: if the merchant voids the paused period's unpaid invoice after the pause, the pause
  credit stays (upgrade/downgrade prorations behave the same, as in Stripe). The dashboard's pause preview shows what
  the first invoice after resume deducts: a pending `cancel_at` credit the pause credit replaces is dropped, an
  invoiced one is reversed on that invoice, so the preview nets it out.
- **Team page**: pending invitations are listed with Revoke and Resend (password confirmation, owners only like the
  rest of the page). Role changes and removals lock the account row and re-check "one owner remains" inside the
  transaction (a real lock on MySQL/Postgres; SQLite serializes writers anyway).
- **Engine throughput**: the gap-free invoice counter caps shard speed-up (a few deadlocks per 18,000 renewals, retried
  next minute); the dashboard overview serves `MetricsService::overview()` from a cached snapshot per account, mode and
  currency (`MetricsSnapshots`), refreshed by `billing:metrics:refresh` every 10 minutes and outdated by a version
  bump on every subscription, item or invoice model write and every customer, subscription or item discount write (audited: the query-builder mass updates in `app/` touch only
  invoice collection fields such as `held_at`, `dunning_ended_at`, `auto_advance` and `hosted_link_renewed_at`, none of which
  the overview reads; a new mass update on MRR data, i.e.
  subscription status, items, discounts or invoice status, amounts and due dates, must call `MetricsSnapshots::bump()` once per batch). After a write the page may show the previous snapshot for up to
  `BILLING_METRICS_MAX_STALE` seconds (default 120, 0 = recompute at once) and says "Updated N min ago"; the first
  load after that window still pays the full computation on a large account. Needs a shared cache (redis/database).
- **aggregate_usage** on legacy metered prices (no meter): `sum` (default), `max`, `last_during_period` and
  `last_ever` (the latest record before the period end, from any earlier period) bill as in Stripe, in summaries,
  previews and invoices. Stripe's few-minute clock-skew grace for `sum` (late records joining the previous period) is
  not implemented: a record must fall inside the current period. Meter-backed prices take their meter's aggregation.
- **Amount cap**: single amounts, invoice totals and customer balances above 10^15 minor units are refused (400).
- **Metered renewals** wait one hour for late meter events, so their grace window starts at finalization, not at
  `current_period_end`; after scheduler downtime that start is late too.
- **Test clocks** left `advancing` by a killed request can be advanced again (to at least the interrupted target)
  or deleted after 15 minutes; until then they stay locked.
- **Keeping discounts by id** (`discounts[][discount]=di_...`, `items[][discounts][][discount]=di_...`) keeps a
  discount the subscription or that item already has, on update and in pending updates (an item discount that ended
  before a pending update applies stays ended). A new subscription or item has none, so an id there is a 400: Stripe's
  reuse of a customer's (ancestor) discount is not supported. MRR history replays customer-level discounts too, while
  the subscription has none of its own (as invoices apply them), and re-values them when one starts or ends.
- **`unpaid` subscriptions** get no automatic requests on any open invoice (manual `request_payment` still works).
  An invoice that was still in grace is held and does not block recovery: once the overdue invoices are paid the
  subscription recovers and that invoice's collection resumes (escalating to `past_due` if its grace has passed). With
  `pause_collection=void` or `mark_uncollectible` set while `unpaid`, renewals are held as drafts (released when the
  pause ends) rather than voided or written off.
- **A `/payment_failed` report during grace** makes the subscription `past_due` at once (documented, by design).
- **Restricted keys** need read scope on every resource they `expand[]` (403 otherwise). Objects Stripe always embeds
  (a subscription item's price, a discount's coupon) are returned with the parent, as in Stripe.
- **Feature limits** are listed per feature under "Known gaps" / "Not done" in `docs/features/*.md`; the ones that
  matter most: report history replays events, which `billing:webhooks:prune` deletes after 30 days; one-time payment links and checkout `mode=payment` guest buyers are hidden `customers` rows (`guest`, left out of `/v1/customers` lists and search, no
  `customer.created`); `BillingException` messages are templates with `:name`
  placeholders plus `replace:` values, translated in the Persian dashboard (`lang/fa.json`; the API text is unchanged and
  `ExceptionTemplatesTest` fails on an interpolated or untranslated message). Only messages that API callers alone see
  (files under `app/Http`, search errors, the portal API, provider callbacks, the suspension gates) stay English, see
  [persian.md](features/persian.md#known-gaps). The platform accounts list reads live MRR from the last
  `billing:metrics:refresh` (at most 10 minutes old, not bumped by writes) and computes live only for accounts that were
  never refreshed.
- **Payment gateways** ([details](features/payment-gateways.md#known-gaps)): the Zarinpal, SEP, Mellat, Parsian,
  Pasargad, Stripe and PayPal drivers were written from documentation without network access and are tested only against faked responses; each
  needs one sandbox run with real credentials before live use (list in the feature guide). `billing:payments:reconcile`
  (every 10 minutes) re-checks connection payments still open with the gateway (a verify that timed out, a PayPal
  order approved without a return) and cancels them as `abandoned` after 48 hours; a SEP verify whose answer was lost
  ("already verified" afterwards) still needs a manual check in the SEP panel. A gateway reporting another amount
  without refunding it fails the payment (`amount_mismatch`) with `payment.requires_refund`; the payment stays flagged
  (`requires_refund_at`) until refunds of the reported amount, in the reported currency, are recorded or issued, and is
  flagged again when the gateway reports such a refund failed. Refunds Stripe or PayPal issued or reported
  (`issued_via` `gateway` or `mirrored`) change only by their webhooks; every other refund, including one the merchant
  recorded on a Stripe or PayPal payment, can be settled or reversed by hand. Refunds that existed before `issued_via`
  were classified by reference shape (`re_`/`pyr_` for Stripe, 17 uppercase characters for PayPal). A credit note that
  names a refund later reversed, failed or canceled turns that share into customer balance credit; the refund-row lock
  and the invoice lock keep concurrent notes from over-claiming one refund (MySQL race test, which fails without them). The SEP, Mellat, Parsian and
  Pasargad test hosts are placeholders; PayPal charges renewals off-session only with the connection's `vault` option (Vault enabled at PayPal,
  vault requests and `vault_id` charges still to be checked in the sandbox); SEP, Mellat, Parsian and Pasargad refunds
  stay record-only, Zarinpal refunds go through its refund API only when the connection has an access token (no
  idempotency key: a refund whose answer was lost must be checked in the Zarinpal panel before a retry); Mellat and
  Parsian do not return the amount on verify, so a mismatch is detected only from the amount the bank posts back. Refunds made in the
  Stripe or PayPal dashboard are mirrored from their webhooks, keyed by the gateway refund id (a refund recorded by hand
  under another reference may be counted twice; a refused one is logged, not recorded). A reversal is refused as a whole
  when the customer balance is in another currency (a webhook reversal is then only logged). Same money is recognised
  by reference: a report under the gateway's reference for less than it collected flags the difference
  (`provider_details.over_collected_amount`, `requires_refund_at`) until refunds reach it, but does not apply it to an
  invoice the report left open. A payment the merchant reported under its own reference stays open when the invoice is
  paid and reconciliation settles it, which can verify or capture it (Zarinpal verify, PayPal capture of an approved
  order) because the report says that money was received; one never confirmed is abandoned after 48 hours. Customer
  balance credit from credit notes lowers revenue once, when a later invoice consumes it; credit never consumed never
  does.
- **Country codes**: every country input is checked against the ISO 3166-1 list (officially assigned codes plus `XK`,
  Kosovo, as Stripe accepts) and stored uppercase. Values saved before the check still read; run
  `php artisan billing:countries:normalize` once after deploying: it lists them (accounts, customer addresses and
  shipping, payment method billing details, tax rates, registrations, rules and head office) and `--fix` uppercases
  them and maps `UK` to `GB` and `EL` to `GR`. Any other value is listed for the merchant to correct and left as it
  is; invoice and checkout snapshots are records and are not touched. Until then automatic tax still uses a stored
  two-letter code that is not in the list. In the dashboard a lowercase code shows uppercase, while a
  code outside the list leaves the country select empty and the customer form asks for a valid country on save. A
  country a gateway sends that is not in the list is left out of the saved payment method's billing details.
- Out of scope for v1: Stripe Tax as a service (automatic tax uses the account's own registrations and rules),
  multi-currency customer balances.

## Next steps to production

1. **CI**: done; the GitLab pipeline is green on SQLite, MySQL and PostgreSQL. Keep it green on every push.
2. **Queue supervisor, cron, nginx**: adapt the samples in `deploy/`; monitor `/health` and `billing:health`, alert
   if `billing:advance` stops (it drives renewals and dunning). Set `BILLING_ENGINE_SHARDS` for large volumes.
3. **Proxies and TLS**: set `TRUSTED_PROXIES`, serve hosted pages, callbacks and the dashboard only over HTTPS;
   `APP_URL` must be the public URL (every emailed link is built on it).
4. **Shared cache and queue** (redis preferred) for locks, rate limits, login throttles and idempotency across servers;
   it also removes most of the per-event fsync cost measured in the load test.
5. **APP_KEY**: back it up; it encrypts webhook secrets, payment gateway credentials, MFA secrets, queued security emails and idempotent responses.
   Rotate with `APP_PREVIOUS_KEYS`.
6. **Mail**: configure a real mailer (password reset, unlock, invitations and security alerts depend on it).
7. **First owner**: `billing:account` prints a one-time password; the owner must change it and enroll 2FA at first sign-in.
8. **Payment gateways**: run each driver once in its sandbox with real credentials (Zarinpal sandbox merchant id
   and a refund access token, test terminals of Saman, Mellat, Parsian and Pasargad and their real test hosts, Stripe test keys plus a webhook endpoint, a PayPal sandbox app plus
   webhook id) and confirm the points listed in [payment-gateways.md](features/payment-gateways.md#before-going-live-sandbox-checks-per-gateway);
   register the server's outbound IP where the gateway filters by IP. Then connect live credentials per merchant in
   Settings > Payment gateways.
9. **Onboarding**: decide whether self-service signup is open (`BILLING_SIGNUP_ENABLED`, off in production by
   default) and grant the operators `/platform` with `billing:platform-admin` (they must enroll 2FA there).
10. **Report history**: done for events: subscription and `invoice.payment_failed` events are kept 400 days
    (`BILLING_REPORT_EVENT_RETENTION_DAYS`), other events 30. Monthly snapshot rows are not built.

## Pilot plan and feature freeze (decided 2026-11-19)

After three outside reviews the platform moves from building features to proving the ones it has. Until the pilot
passes, only bug fixes, security, stability, a legal requirement that blocks a pilot customer, and work on the list
below are accepted. The tax authority's e-invoicing system (سامانه مودیان) may get a design document during the
freeze, not an implementation, unless a pilot customer needs it to start.

| Step | Work | State |
|---|---|---|
| 1 | Sandbox runs of Zarinpal, Saman and Mellat with real test credentials ([checklist](features/payment-gateways.md#before-going-live-sandbox-checks-per-gateway)), including verify timeouts, a lost callback after a successful payment, repeated callbacks, amount mismatches and a return after the session expired | waiting for credentials |
| 2 | Review of every tenant scope bypass (`withoutGlobalScopes`, raw queries) | done, see below |
| 3 | Usage origin on metered lines (`usage` on invoice lines and invoice items) | done |
| 4 | `calculation_version` on finalized invoices (`InvoiceCalculator::VERSION`) | done |
| 5 | Pilot with one or two real merchants | after 1 |
| 6 | Monthly financial snapshots, if 400 days of events prove too short | after 5 |
| 7 | Design of a separate e-invoicing module fed by internal domain events, with per-account taxpayer credentials and its own legal status beside the payment and invoice statuses | design only |
| 8 | Settlement reconciliation (bank or Shaparak reports), only if pilot merchants ask; first find which gateways give settlement data by API and which only as files | not started |

Pilot pass/fail criteria:

| Criterion | Check | Pass |
|---|---|---|
| Payment integrity | daily comparison of each gateway's report with `payments`, for payments older than the 48-hour reconciliation window | no successful payment missing or mismatched |
| Tenant isolation | the step 2 review plus tests for every public token page | no cross-account or cross-mode read or write |
| Invoice auditability | every finalized invoice's total rebuilt from its lines (`usage`, discounts, credits, taxes) | no unexplained difference |
| Webhooks, renewals, recovery | already covered by `CrashProbeTest`, `tests/Feature/Concurrency` and the downtime probes; in the pilot watched through `billing:health` and an alert when `billing:advance` stops | no lost event, no duplicate invoice, overdue work completed after a restart |

**Tenant scope review (step 2).** All 55 `withoutGlobalScopes` sites and the raw queries in `app/` were read. None
reads or writes across accounts or modes. Public pages find their row by a random token or its hash, then switch to
that row's account and mode before anything else. Jobs take the context from the row they load. Webhook delivery
re-checks that delivery, event and endpoint share an account and mode. With no context, a scoped query matches nothing.
Fixed: the report CSV download (`/files/report_runs/{id}`) looked the run up before checking the key, so an unknown id
and a real one answered differently, and it skipped the suspension and live-access check every API route makes; it now
authenticates first and answers 404 alike. Left as hardening, none cross-tenant:
- Invoice, credit note and quote `hosted_token`s are stored in plaintext; checkout and portal tokens are hashed.
- Credit note links never expire.
- The signed POST-redirect link (`/pay/redirect/{payment}`) has no expiry.
- Hosted pages do not check account suspension.
- A custom product `id` taken by another account falls back to a generated id, which still shows that the id exists
  elsewhere, because product ids are a global key.

## Pre-pilot review (2026-11-19)

Six read-only reviews (sandbox, API surface, payment seam, customer-facing pages, dashboard, billing core), each
finding checked against the code before it was fixed. No cross-tenant access, injection, XSS, CSRF or mass assignment
was found. `composer audit` reported 10 advisories in `symfony/*` and `laravel/framework`; the packages were updated
and it now reports none (`npm audit` too). Regression tests: `tests/Feature/Probe/EngineReviewProbeTest.php`,
`ApiReviewProbeTest.php`, and additions to the sandbox, team, login and bank driver tests.

Fixed, most severe first:

| Area | Defect | Fix |
|---|---|---|
| Payments | Two returns of one Parsian or Mellat payment could run side by side: the genuine one settled the invoice while a tampered copy made the driver ask the bank for a reversal | one verification per payment at a time (`payment-verify` lock in `handleReturn` and `reconcile`); the second finds the payment final |
| Subscriptions | A first invoice settled at finalization (free price, 100% coupon, customer balance) left the subscription `incomplete`, and it expired after 23 hours | `create()` recovers the subscription when its first invoice is already paid |
| Team | An owner could attach any existing user of another account without consent, then read their sign-in events and lift their login lock | existing users also get an invitation and join only by accepting while signed in as themselves; only the user's home account can unlock |
| Renewal | More than 250 pending invoice items stopped a subscription's renewal for good | the renewal takes as many pending items as fit, oldest first |
| Usage | Usage billed by one subscription was billed again by the customer's next subscription on the same meter once the first ended, paused or lost the item | the next item takes over from that moment (`UsageAggregator::handOver`) |
| Usage | A deferred renewal was repriced at the item's current price; a subscription ending during the deferral left its renewal draft unbilled; an anchor reset billed an event stamped after it twice | the line keeps its drafted price; `end()` issues the waiting draft; arrears end at the reset |
| Thresholds | The threshold was compared in the price's default currency, and a threshold invoice dropped the usage of items other than a swapped one | subscription currency; arrears start at the period start |
| Payments | Money a bank kept after refusing a reversal was treated as a plain decline | flagged `requires_refund_at`, refundable, no dunning attempt |
| Payments | A gateway refund retried after an unanswered attempt could be issued twice once the webhook mirrored the first | the retry returns the mirrored refund |
| Sandbox | One failing account stopped every later reset; a held lock was a 500; deploying the feature or picking an interval reset old accounts within the hour; test payments could reach the live external endpoint on a server not named `production` | per-account isolation and retry; null on a held lock; `sandbox_schedule_from`; test mode never falls back to live credentials outside local and testing |
| API | Requests without a valid key were unthrottled and each wrote a request log row; report runs, PDFs and test deliveries had only the per-key limit; `expand[]=payment_method` skipped the `payment_methods` scope; a restricted key could replay another key's idempotent response | per-IP cap before any lookup (`BILLING_RATE_LIMIT_UNAUTHENTICATED`); `billing.limit` per account and mode; scope added; restricted keys replay only their own requests |
| Checkout | A customer name with line breaks injected markdown blocks into merchant-branded email; a backslash passed a wildcard redirect allow-list; a deactivated payment link still completed open sessions; unpaid submissions used up a link's limit | names are single-line at input and in mail; backslash refused; `accepting()` checked at completion; the place is given back when the invoice is voided |
| Dashboard | Chart widgets polled every 5 seconds, so the idle timeout never fired; every role could read the audit log; the platform panel skipped the forced password change; a CSV column allowed formula injection | polling off; audit log for owners and admins; shared enforcement; column escaped |
| Operations | `billing:health` said nothing about unsafe production settings; the nginx sample ran any `.php` under `public/` | production warnings (debug, http `APP_URL`, insecure cookie, log mailer, sync queue); only `index.php` runs |

Left open, none of them a cross-tenant or money-loss defect:

- Checkout: an unpaid one-time session keeps its place under a payment link's limit until its invoice is voided, and
  a promotion code redemption used by an unpaid submission is not returned. Submissions are capped at 10 a minute per IP.
- A portal link and the login unlock link act on a plain GET (a mail scanner that opens links uses them up); signup
  tells whether an email is registered.
- Hosted pages send `frame-ancestors` only, not a full CSP; no trusted-hosts list is set (emails are built on
  `APP_URL` in queue workers, so keep `QUEUE_CONNECTION` off `sync`).
- The Filament export download route runs outside the dashboard's idle-timeout middleware; CSV exports, email changes
  and entering live mode are not in the audit log.
- SEP: the verify answer is not tied to the payment by a unique `RefNum` claim, and the amount field it reads must be
  confirmed in the bank's sandbox (step 1 of the pilot plan).
- Test mode: any request may name a `test_clock`, which also moves signed-link expiry inside that request.
- Editing the quantity of a usage invoice item the system created reprices it and leaves its `usage` record stale.
- Sandbox: a dashboard "reset now" runs inside the request, and eight small tables it empties have no index on
  `account_id`; `billing:webhooks:prune` deletes in single statements.

## Positioning work (2026-11-30)

Research into Stripe Billing's documented limits (report in `reports/`, Persian) led to four engine changes, each with
tests, described in the README section "Why this exists":

- **Late and cancelled usage is never dropped.** `billing:usage:reconcile` (hourly) recounts finalized metered lines
  whose meter received or cancelled an event after they were counted, records a `billing.usage_correction`
  (`GET /v1/billing/usage_corrections`, `billing.usage_correction.created`) and, by default, bills the difference on the
  next invoice (`late_usage`: `invoice_next` or `record`). Tests: `tests/Feature/Usage/UsageCorrectionsTest.php`.
- **Invoices can be replayed.** `billing:invoices:verify` recomputes the money math of finalized invoices with the same
  calculator and recounts metered usage as it stood at `usage.computed_at`. Invoices with automatic tax or older
  `calculation_version`s are skipped, not replayed. Tests: `tests/Feature/Invoices/InvoiceVerifyTest.php`.
- **Events carry `object_version`**, a per-object counter raised in the transaction of the change, so receivers can
  drop out-of-order events without refetching. Test: `tests/Feature/Webhooks/WebhooksTest.php`.
- **Test clocks hold 100 customers by default** (`BILLING_TEST_CLOCK_MAX_CUSTOMERS`; Stripe allows 3).

Second round, same day:

- **Dunning policies** (`billing.dunning_policy`, `/v1/billing/dunning_policies`): a whole collection schedule per
  subscription or customer, precedence subscription, customer, account. Payment requests name their policy.
- **Access cutoff** (`access_cutoff_days`): a `past_due` subscription loses entitlements on a deadline of its own
  (`access_suspended_at`) while requests continue; recovery restores it. Test: `tests/Feature/Renewal/DunningPolicyTest.php`.
- **Stripe import** (`billing:import:stripe`): read only on Stripe, idempotent, mode-checked, no double billing at
  cutover, skips with reasons, dry run by rollback. Test: `tests/Feature/Import/StripeImportTest.php`.
- **Compatibility with Stripe's own PHP library** (`stripe/stripe-php`, dev dependency). Test:
  `tests/Feature/Sdk/StripeSdkCompatibilityTest.php`.
- **Design records** in [decisions/](decisions/README.md): problem, decision, rejected alternatives and costs.
- **Dependencies:** 25 advisories published 21-28 November (Filament authorization and XSS, Symfony routing and
  mailer TLS, league/csv) cleared by updating Filament to 5.12.3, Symfony to 8.2, Laravel to 13.44.1 and league/csv to
  9.30; `composer audit` is clean.

Still open for that positioning: real sandbox runs of the gateway drivers, the import of discounted, taxed and metered
subscriptions, compatibility tests in languages other than PHP, and dunning policies in the dashboard (API only).
License: MIT (`LICENSE`, also in `sdk/php`).

CI note: the GitLab pipelines since 2026-11-12 did not run (`ci_quota_exceeded`), so the MySQL and PostgreSQL results
above predate the last three rounds of changes.
