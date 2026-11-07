# Self-service onboarding and platform admin

Two additions: anyone can sign up for a test-mode account (behind a flag), and the platform operator gets a
separate panel to approve live access and suspend accounts. The API-visible changes are two new 403 error codes,
the read-only `GET /v1/account` and the `account.updated` event.

## Signup (`/dashboard/register`)

Enabled by `BILLING_SIGNUP_ENABLED` (`config('billing.signup.enabled')`). The default is **off** unless
`APP_ENV=local`. While it is off, `/dashboard/register` is 404 and the login page has no "Sign up" link. The panel
registers the route at boot, so changing the flag needs a config cache refresh.

The form asks for name, company/product name, email and password. Submitting it creates, in one transaction:

- an `Account` with `self_service = true` and `live_enabled = false`,
- a `User` that is the account owner (home membership, role `owner`),
- one **test-mode secret key** named "Default secret key". No live key is created.

The plaintext key is kept encrypted in the cache for `key_reveal_days` (7) and shown **once**, in the reveal modal
the first time the user opens Developers > API keys while working in that account. After that only the prefix and last four characters exist.
Lost it? Roll or create a key.

Rules on the form:

| Rule | Detail |
|---|---|
| Email verification | Filament `emailVerification()`. A self-service owner is redirected to the verification prompt until `email_verified_at` is set. Operator-created users (`billing:account`, team invites into non-self-service accounts) are treated as verified: `User::hasVerifiedEmail()` only insists for users whose home account is `self_service`. |
| Throttle | `max_per_hour` (5) successful signups per IP per hour, on top of Filament's 2 attempts per minute. |
| Password | The dashboard password policy (`App\Security\PasswordPolicy`: 12 to 128 characters, common-password blocklist, optional breach check) plus a check that it does not contain the email or name. |
| Email | RFC format, unique, and not in `blocked_email_domains` (a short list of disposable providers, subdomains included). Uniqueness compares `lower(email)`, so an older mixed-case user also blocks the address; new emails are stored lowercased. `BILLING_SIGNUP_CHECK_MX=true` additionally requires an MX or A record for the domain (needs outbound DNS). |

## Live mode is locked until approved

`accounts.live_enabled` is the gate. Self-service accounts start at `false`; existing accounts and accounts made
with `billing:account` keep `true` (the column default), so nothing changes for them.

While `live_enabled = false`:

- `ApiKey::issue(..., livemode: true)` throws (dashboard cannot create live keys, `billing:account` is unaffected
  because the account is enabled).
- A live key (for example one issued before access was revoked) is refused by the API with
  `403 live_mode_not_enabled`. Test keys keep working.
- The dashboard forces test mode even if the user's stored mode is live; the Test/Live switch shows
  "Live (locked)" and the mode endpoint refuses `live` with a notification.

Existing live data is not deleted when access is revoked, and the engine keeps renewing live subscriptions
(see "Suspension" below for the same reasoning). Approving again restores everything.

### Onboarding checklist

The overview shows a "Get started" widget to accounts younger than `billing.onboarding.checklist_days` (30) while
any step is open, and to any account of any age whose live mode is locked and not yet requested (including after a
revocation), so the request action is always reachable. Completion is computed from data in test mode, nothing is stored:

1. Create a product and price: a price exists.
2. Add a webhook endpoint: an endpoint exists.
3. Create and use an API key: a test key has made a request, or the account has more than one test key.
4. Test a subscription with a test clock: a subscription belongs to a customer attached to a test clock.
5. Request live access: access was requested (or granted).

"Request access" (owners only, `account.manage`) sets `accounts.live_requested_at` and writes
`account.live_access_requested` to the audit log, once: the update is guarded on `live_enabled = false` and
`live_requested_at IS NULL`, so a double click or a concurrent request is a no-op. The account must be the active
dashboard account (the role gate resolves against it). Every platform admin gets a queued `LiveAccessRequested` email, and the request shows up in the platform panel (filter "Live access requested").

## Platform panel (`/platform`)

A second Filament panel (`PlatformPanelProvider`, own login at `/platform/login`). Access requires
`users.is_platform_admin = true`; there is deliberately no UI to grant it:

```
php artisan billing:platform-admin admin@example.com           # grant (user must exist)
php artisan billing:platform-admin admin@example.com --revoke
```

Pages:

- **Accounts**: name, owner, created, status (Test only / Live requested / Live enabled / Suspended), customers
  and subscriptions as `live / test` counts, and **live MRR per currency** (same figures as
  `MetricsService::currentMrr()` in live mode, computed for the whole page at once by `MetricsService::liveMrrForAccounts()`:
  the query count follows the number of subscriptions in chunks of 500, not the number of rows). Actions: approve live, revoke live, suspend (with reason), unsuspend.
- **Audit log**: actions across all accounts (time, account, mode, actor, action, object type and id). The
  `before`/`after` payloads are not shown.
- **System health**: the `HealthCheck` report (scheduler, queue, webhooks, dunning), counts only.

Privacy: the panel never activates a `BillingContext`, so tenant models are unreadable there. Aggregates are
computed by queries that return numbers (counts, MRR sums), never records. Platform admins cannot open the tenant
dashboard unless they are also members of an account. Every action is re-authorised in `PlatformAccounts` (not
just by the panel gate), written to the **account's own audit log** (`platform.live_access_approved`,
`platform.live_access_revoked`, `platform.account_suspended`, `platform.account_unsuspended`, actor = the admin)
and emailed to the account owners, by home account or membership (`AccountAccessChanged`). Both notifications are
queued, so a mail outage cannot fail a decision that is already committed. Signup-supplied text (account name,
email) is Markdown-escaped in the admin email so it cannot render as a link. Each action is a
guarded transition (approve needs `live_enabled = false`, suspend needs `suspended_at IS NULL`, and so on, checked
under a row lock): a replayed Livewire call or two admins acting at once change, log and email exactly once; the
losing call returns `false`. The audit `before` holds the row's actual previous values. Both this and the team page's
"at least one owner" rule are exercised by real parallel processes on MySQL (`tests/Feature/Concurrency`): owners
demoting or removing each other, and approve/revoke/suspend/unsuspend on one account, always end with one owner and
audit rows that form a valid transition chain.

## Suspension

`accounts.suspended_at` (+ `suspended_reason`).

| Surface | While suspended |
|---|---|
| API (any key, test or live) | `403 account_suspended` |
| Dashboard | Readable; red banner; the `billing.write`, `developers.write`, `settings.write` and `account.manage` gates are denied, so every resource action and form is hidden |
| Billing engine | **Keeps running**: periods roll, renewal invoices and dunning continue |
| Webhooks | **Keep being delivered** |
| Hosted invoice, checkout and portal pages | Unchanged (they are for the merchant's customers) |

Reasoning: suspension stops the merchant from operating through the API/dashboard, but silently freezing
subscriptions would mis-bill their customers and drop events they rely on. If an account should stop billing
entirely, the operator cancels its subscriptions through the merchant or does it as a separate decision.

## Account resource and `account.updated`

`GET /v1/account` (scope `account`, read) returns the account's safe settings and its approval and suspension state
(details in [api.md](../api.md#account)). `account.updated` fires, with `previous_attributes`, when the platform
approves or revokes live access, suspends or unsuspends (`PlatformAccounts`), and when the owner saves a changed
name, support email, country, default currency, language, time zone, Persian digits or rial display on Dashboard >
Settings > Account (`AccountEvents`). A save that changes nothing exposed (for example only the two-factor requirement)
emits nothing. The payload is the API resource: no keys, no MFA setting, no suspension reason. Country
(`accounts.country`, migration `2026_12_04_000100_add_account_country_misc`) is new; the default currency is
`settings.default_currency`, editable on the account page. The page stores it only when the merchant changed it or one was
already stored, so an account that never chose a currency keeps following `config('billing.default_currency')`. The country must be
an ISO 3166-1 alpha-2 code from `App\Billing\Support\Countries` (case-insensitive, stored upper case), not any two letters.

## Errors

```json
{"error": {"type": "invalid_request_error", "code": "account_suspended", "message": "This account is suspended. Contact support to restore access."}}
{"error": {"type": "invalid_request_error", "code": "live_mode_not_enabled", "message": "Live mode is not enabled for this account yet. ..."}}
```

Both are HTTP 403 and apply before key scopes, rate limiting and idempotency.

## Configuration

`config/billing.php` > `signup` and `onboarding`; environment: `BILLING_SIGNUP_ENABLED`,
`BILLING_SIGNUP_MAX_PER_HOUR`, `BILLING_SIGNUP_CHECK_MX`. Migration:
`2026_11_16_000100_add_onboarding_and_platform_columns.php` (`accounts.live_enabled`, `self_service`,
`live_requested_at`, `live_approved_at`, `suspended_at`, `suspended_reason`; `users.is_platform_admin`).

## Deliberate differences from Stripe

Stripe has no equivalent of a platform-level account lock for a standalone account; the nearest concepts are
account `charges_enabled` for connected accounts and restricted accounts. The 403 codes follow the existing
`api_key_*` naming instead.

## Security

- Platform sign-in uses the dashboard's security: the same throttled login with lockout, mandatory two-factor
  authentication (platform admins always need it), session timeouts and security headers. Approve, revoke,
  suspend and unsuspend need a recent password confirmation, checked again in `PlatformAccounts`.
- A self-service owner confirms the email first, then is sent to set up two-factor authentication (owners
  always need it), then reaches the dashboard. Live mode needs both platform approval and the per-session
  password confirmation.

## Known gaps

- The accounts list reads live MRR from the `MetricsSnapshots` cache (`billing:metrics:refresh`, at most 10 minutes old,
  not bumped by writes) and computes it live in one batch only for accounts that were never refreshed, so the first load
  after signup of a very large account pays a full subscription scan.
- A suspended account cannot read `GET /v1/account` (403 like every call), so the `account.updated` webhook is how an
  integration learns about a suspension.
