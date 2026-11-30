# Sandbox (test mode)

Every account's **test mode is its sandbox**: the same code, routes, dashboard and hosted pages as live mode, with a
separate data set (`livemode = false`) and its own `sk_test_` / `rk_test_` keys. Because it is the same code, every
feature added to the platform is in the sandbox the moment it ships; nothing has to be registered for it.

It is safe for any test by construction:

- **No real payment.** Test mode never reaches a gateway's production system and never charges a real card (see
  [Payments in test mode](#payments-in-test-mode)).
- **No email to real customers.** Test-mode customer emails go only to the account's own team (see
  [Emails in test mode](#emails-in-test-mode)).
- **No mixing with live.** Test data, keys, events and webhooks are a separate data set; a test event never reaches a
  live webhook endpoint (webhooks do go to the merchant's own test-mode endpoints, which is how integrations are tested).

It also has a **scheduled reset**: the sandbox's data is deleted on a schedule so testers start from a
clean account, while its setup is kept so integrations keep working.

Code: `app/Billing/Services/SandboxReset.php` (schedule and reset), `app/Console/Commands/ResetSandboxes.php`
(`billing:sandbox:reset`), `app/Filament/Pages/SandboxSettingsPage.php` (Settings > Sandbox),
`resources/views/components/dashboard/sandbox-notice.blade.php` (test-mode notice),
`app/Billing/Payments/Providers/SandboxProvider.php` + `app/Http/Controllers/SandboxCheckoutController.php` (payment
simulator), `CustomerNotifier::deliver()` (test-mode email rule). Tests: `tests/Feature/Sandbox`.

## What a reset deletes and keeps

A reset deletes every row with the account's `account_id` and `livemode = false` from every table that has both
columns, except the tables in `billing.sandbox.keep`:

| Kept (setup) | Deleted (data) |
|---|---|
| `api_keys`, `webhook_endpoints`, `payment_gateways`, `billing_portal_configurations`, `billing_settings`, `dunning_policies`, `tax_settings`, `tax_registrations`, `tax_rules`, `audit_logs` | customers, catalog (products, prices, features, coupons, promotion codes, tax rates), subscriptions and schedules, invoices, credit notes, quotes, payments and refunds, payment methods, checkout and portal sessions, payment links and pricing tables, meters and usage, entitlements, test clocks, events and webhook deliveries, request logs, idempotency keys, report runs and exports (with their CSV files), numbering sequences |

- Live data and other accounts are never touched; users, team and the account's own settings and branding live
  outside test mode and stay as they are.
- **Future tables are covered automatically.** The table list is read from the database schema at run time (any
  table with `account_id` + `livemode`, which PLAN.md requires of every tenant table), and the deletion order is
  derived from the foreign keys (children first). A new module needs no change here; only a new *setup* table that
  should survive a reset is added to `keep`.
- A kept customer portal configuration that named products for plan switching loses those products (they were
  deleted) and has plan switching turned off until products are chosen again.
- Invoice and credit note numbers start again at 1. The overview metrics are recomputed.
- Large tables are deleted in chunks of 1,000 rows; a lock per account keeps two resets of the same account apart.

## Schedule

`billing:sandbox:reset` runs hourly and resets every account whose next reset is due. The interval is:

1. the account's own choice (Settings > Sandbox), when the platform still offers it in `billing.sandbox.choices`;
2. otherwise the platform default `billing.sandbox.reset`.

Values: `never`, `daily`, `weekly`, `monthly`, or a number of days (for example `10`). The next reset is the interval
after the latest of: the last reset (`accounts.sandbox_reset_at`), the last change of the account's schedule
(`accounts.sandbox_schedule_from`, also set for every account when the feature was deployed) and the account's
creation. So choosing an interval, or deploying the feature, never makes a reset due at once. A reset is due from the
start of its hour, so a daily reset comes every 24 hours. One account's failed reset is reported and does not keep the
accounts after it from theirs; a test-mode write landing mid-reset makes the reset repeat its pass.
`monthly` keeps the day of the month where possible (31 Jan + 1 month = 28/29 Feb).

| Variable | Default | Meaning |
|---|---|---|
| `SANDBOX_RESET` | `monthly` | platform default interval |
| `SANDBOX_RESET_CHOICES` | `never,daily,weekly,monthly` | intervals accounts may pick; leave out `never` to force resets |

## Dashboard and API

- **Settings > Sandbox** (owners and admins): pick the interval (or the platform default), see the last and next
  reset, and **Reset sandbox now** (password re-confirmation; audit log `sandbox.reset`, schedule changes
  `sandbox.schedule_changed`).
- While a user works in test mode, every dashboard page shows the next reset date.
- `GET /v1/account` returns `sandbox: {reset_interval, last_reset_at, next_reset_at}`.
- Run one account by hand: `php artisan billing:sandbox:reset --account=acct_...`.

## Payments in test mode

Every test-mode payment ends in one of two places, and neither moves money:

| Where | When |
|---|---|
| **The built-in simulator** (`sandbox` provider, `app/Billing/Payments/Providers/SandboxProvider.php`) | the account has no active test-mode connection; or the connection's gateway has no official sandbox (Saman/SEP, Mellat, Parsian, Pasargad and any new driver that does not declare one) |
| **The gateway's official sandbox** | Stripe (a test connection only accepts `sk_test_` keys and test-mode objects), PayPal (`api-m.sandbox.paypal.com`), Zarinpal (`sandbox.zarinpal.com`) |

- A driver declares `sandbox: true` in its `GatewayDefinition` only when the gateway has an official sandbox that the
  driver uses for test connections. The default is `false`, so a **new driver is simulated in test mode** until
  someone checks its sandbox: a mistake can only make test mode safer. `GET /v1/payment_gateways/drivers` shows it as
  `test_mode: simulated | gateway_sandbox`, and Settings > Payment gateways shows a "Test payments" column in test mode.
- A simulated test connection needs no credentials and the gateway is never called. If a bank issued you a test
  terminal and you want test mode to use its test endpoint, list the driver in `SANDBOX_REAL_GATEWAYS` (for example
  `mellat`).
- The simulator never runs in live mode: it refuses live payments, cannot be chosen as a provider in live mode and
  its page only shows test-mode payments.
- With test connections that cannot take a payment (wrong currency, amount below the minimum), test mode answers
  `payment_gateway_unavailable` as live mode would; the simulator only stands in when there is no connection at all.

### The simulated checkout

A customer-present payment (hosted invoice, Checkout, payment links and pricing tables, customer portal, `POST
/v1/payments`) sends the customer to `/sandbox/pay/{token}`. The tester enters a test card and presses **Pay**, or
**Cancel payment** (a customer who gives up at the gateway). The choice is stored on the payment, then the customer
goes through the normal return (`/pay/return/{token}`), so the result is settled exactly like a real gateway's:
events, webhooks, invoice status, dunning attempts.

| Card | This payment | Later automatic charges (renewals, dunning) |
|---|---|---|
| `4242 4242 4242 4242`, `5555 5555 5555 4444` | approved | approved |
| `4000 0000 0000 0002` | declined `card_declined` | declined `card_declined` |
| `4000 0000 0000 9995` | declined `insufficient_funds` | declined `insufficient_funds` |
| `4000 0000 0000 0069` | declined `expired_card` | declined `expired_card` |
| `4000 0000 0000 0127` | declined `incorrect_cvc` | declined `incorrect_cvc` |
| `4000 0000 0000 0341` | approved | declined `card_declined` (test failed renewals and dunning) |
| `4000 0025 0000 3155` | approved | declined `authentication_required` |

Any other number, real cards included, is refused on the page and never stored. An approved card is saved on the
customer (`sbx_card_...`) and charged by the simulator for off-session renewals. Refunds of simulated payments
succeed at once (`sbx_re_...`).

## Emails in test mode

Customer emails (invoices, receipts, reminders, refunds, ...) in test mode are only sent when the customer's email
belongs to a member of the account's team, as Stripe does; any other recipient is recorded in
`customer_notifications` with `suppressed = true` and not sent. Create test customers with your own team address to
receive them. `SANDBOX_EMAIL_CUSTOMERS=true` lifts the rule (for a staging server whose mail goes to a catcher).

| Variable | Default | Meaning |
|---|---|---|
| `SANDBOX_REAL_GATEWAYS` | | drivers without an official sandbox that test mode may still call (a bank-issued test terminal) |
| `SANDBOX_EMAIL_CUSTOMERS` | `false` | send test-mode customer emails to any address |
