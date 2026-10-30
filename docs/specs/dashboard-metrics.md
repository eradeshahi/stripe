# Spec: Dashboard billing metrics, list/detail screens and developer tools

Sources: docs.stripe.com (Billing analytics, subscription overview and webhooks, invoice workflow transitions, event
types, Smart Retries) fetched during research; screen layouts and action menus are written from knowledge of the
Stripe Dashboard (not in the docs) and are marked "(UI knowledge)". Where Stripe's exact internal formula is not
published, the choice we implement is marked **[ours]**.

---

## 1. Billing overview metrics (definitions we implement)

All amounts are integer minor units in one currency per query (`currency` selector; no FX, so no FX adjustment term).
All metrics are scoped by `account_id` + `livemode`. Time zone for charts = account time zone (`accounts.timezone`,
default UTC); CSV exports are UTC (as Stripe does).

### 1.1 Per-subscription MRR (the building block)
`mrr(sub, at)` = sum over subscription items of the monthly-normalised recurring amount:

| interval | normalisation |
|----------|---------------|
| day | amount * 365 / 12 / interval_count **[ours]** |
| week | amount * 52 / 12 / interval_count **[ours]** |
| month | amount / interval_count |
| year | amount / (12 * interval_count) |

Item amount = price amount after `quantity`, `billing_scheme` (tiers, `transform_quantity`) but BEFORE tax.
Rules (Stripe):
- Only subscriptions with status `active` or `past_due` count. `trialing`, `incomplete`, `incomplete_expired`,
  `paused`, `unpaid`, `canceled` contribute 0. (`pause_collection` leaves status unchanged -> still counted.)
- Tax is excluded (our invoices keep tax separate, so use pre-tax amounts).
- Metered (usage_type=metered) items are excluded from MRR (Stripe: usage MRR is a separate preview). We expose
  usage revenue separately.
- Free subscriptions (MRR 0) are not subscribers.
- Trial: legacy subscription-level trial (`trial_end`) -> whole subscription excluded while `trialing`. We have no
  item-level trial offers in v1.
- Discounts: Stripe default = discounts NOT subtracted, except permanent (`duration=forever`) recurring discounts
  which are always subtracted. Two toggles (`billing_settings.metrics`): `subtract_recurring_discounts`,
  `subtract_one_time_discounts` (both default false). When on, apply percent_off/amount_off of subscription-level and
  customer-level discounts, floor at 0. A subscriber whose MRR drops to 0 through a 100% coupon is churned (and
  reactivated when the coupon is removed).
- Scheduled cancel (`cancel_at_period_end`) keeps MRR until it actually cancels.

### 1.2 Headline metrics

| Metric | Definition |
|--------|------------|
| MRR | sum of `mrr()` of all counted subscriptions at the end of the interval |
| ARR | MRR * 12 (Stripe shows ARR as MRR*12; not separately configurable) |
| Active subscribers | distinct customers with total MRR > 0 across counted subscriptions (a customer with 2 subs = 1) |
| New subscribers | customers whose first-ever MRR>0 moment falls in the period. Excludes free/trial, excludes extra subs of existing subscribers, excludes reactivations |
| Reactivated subscribers | customers who had churned earlier and return to MRR>0 |
| Churned subscribers | customers whose MRR went from >0 to 0 (all subs canceled/unpaid/100%-discounted) in the period |
| Active subscriber growth | start + new + reactivated - churned = end |
| Subscriber churn rate | churned in last 30 days / (active 30 days ago + new in last 30 days). Example: 100/(1000+100)=9.1% |
| ARPU | total MRR / active subscribers (0 when no subscribers) |
| Subscriber LTV | ARPU / subscriber churn rate (null if churn rate is 0) |
| Past due | count and MRR of subscriptions with status `past_due` (still inside MRR) |
| Gross volume / revenue | sum of `invoice.amount_paid` for invoices paid in the period (merchant-reported payments; tab "Revenue") |
| Net volume | gross volume - refund references recorded in the period **[ours]** |
| Trials: new trials | subscriptions that entered `trialing` in the period (subscription-level in v1) |
| Trial conversion rate | trials that converted to paid in last 30d / trials that ended in last 30d (can exceed 100%) |

Active-subscriber timing (configurable, `billing_settings.metrics.active_when`): `period_start` (default; counted
when the first period begins) or `first_payment` (counted when first invoice is paid). We implement both; with
`first_payment`, `allow_incomplete` subs with an unpaid first invoice are not counted.

### 1.3 MRR movement ("MRR growth" roll-forward)
`end = start + new + reactivation + expansion - contraction - churn`.
- new: customer's first-ever positive MRR.
- reactivation: customer had positive MRR before, 0 earlier in the period/immediately before, positive now.
- expansion: existing subscription MRR increases (upgrade, quantity up, price change, discount removed).
- contraction: existing subscription MRR decreases but stays > 0 (downgrade, discount added when toggled on).
- churn: MRR goes to 0 (cancel, unpaid, 100% discount).
- Churned revenue = churn MRR + contraction MRR (Stripe's definition; example: 120/yr cancel + 50->25 downgrade
  = 10 + 25 = 35).
- Revenue churn rate **[ours]** = churned revenue / MRR at start of period.
- Net revenue retention (cohort) = MRR at month N of the cohort / starting cohort MRR (can exceed 100%).
- Logo (subscriber) retention (cohort) = remaining subscribers / starting subscribers; cohort = month of first
  positive MRR.

### 1.4 How to compute (implementation notes)
Stripe keeps an append-only log ("Customer MRR changes": new, upgrade, downgrade, reactivation, churn). We do the
same: table `mrr_movements`
(`id, account_id, livemode, customer_id, subscription_id nullable, currency, type enum[new,expansion,contraction,
churn,reactivation], amount (signed int, monthly units), mrr_before, mrr_after, occurred_at, event_id nullable`).
Write a row from `SubscriptionService` / engine whenever a subscription's counted MRR changes (create/activate,
item change, status change into/out of {active,past_due}, discount change, cancel). A `MetricsService` reads the log:
- MRR at time T = sum of `amount` of all rows with `occurred_at <= T` for the currency (so it is also a snapshot
  source).
- Subscriber state per customer derived by replaying `mrr_after` by customer.
- Daily snapshot table `metric_snapshots(account_id, livemode, date, currency, mrr, active_subscribers,
  new_subscribers, churned_subscribers, trialing, past_due)` written by the scheduler at 00:05 account-time, used for
  chart series; "today" is computed live. Backfill command rebuilds snapshots from the log (idempotent).
- Recompute fallback: `billing:rebuild-metrics` regenerates the whole log from subscriptions + events for an account.

### 1.5 Billing overview page layout (UI knowledge)
Top: date range (7d/4w/3m/6m/12m/custom), interval (day/week/month), compare toggle (previous period / year),
`Configure` button (section 1.1 toggles + active subscriber timing), `Report downloads`.
Cards with sparkline + delta vs previous period: **MRR**, **Net volume / Gross volume**, **Active subscribers**,
**Subscriber churn rate**, **ARPU**, **Trial conversion**, **Past due invoices (count and amount)**.
Tabs (each metric opens a detail chart + table with `Export`): Revenue (MRR, MRR growth, ARR, ARPU, gross volume),
Subscribers (active, new, growth), Trials (new, conversion), Churn (subscriber churn rate, churned revenue,
retention cohorts), Usage (aggregate usage per meter, usage revenue), Collections (AR aging: unpaid open invoice
balances in buckets current / 1-30 / 31-60 / 61-90 / 90+ days past `due_date`).
"Explore" on MRR growth and churned revenue: filter and group by product or price; drill into rows to see the
underlying customers/events. Disabled when more than one currency.
Prebuilt CSV reports: **MRR per subscriber per month**, **Subscription metrics per month** (MRR roll-forward,
subscriber roll-forward, retention, ARPU/LTV), **Customer MRR changes** (the movement log). Dates in UTC.

---

## 2. Dashboard screens and actions (UI knowledge, mapped to our API)

Common list behaviours: filter chips (status, created date, email/id search, product, price, collection method),
saved sort by created desc, cursor pagination, CSV export of the filtered list, row click to detail page, detail
page has header with primary actions (menu "..."), timeline of events, metadata editor, and a "Logs" / "Events"
section showing related API requests and events. Test/live toggle switches the whole dashboard.

### 2.1 Customers
List columns: name/email, default payment method (merchant-reported label, optional), created, total spend
(sum paid invoices), payments count, refunds, dispute loss (omit), balance. Filters: created, email, delinquent
(has past_due sub), subscription presence/status.
Detail: overview (spend, refunded, balance), subscriptions, invoices, payments, credit balance + transactions,
discounts, tax IDs (skip), billing details (address, phone), metadata, events timeline.
Actions: create/edit, delete (Stripe allows it; cancels active subs immediately, emits `customer.deleted`), create subscription, create invoice, add credit balance, apply coupon/promotion code,
copy ID, "View in test mode" counterpart (skip).
Our adaptation: no cards. "Payment methods" is replaced by `invoice_settings.payment_reference` free text and
`metadata`; `default_payment_method` absent.

### 2.2 Subscriptions
List columns: customer, product(s)/plan, amount, billing interval, status badge, next invoice/renewal date,
started, collection method. Status filter: All, Active, Past due, Unpaid, Canceled, Incomplete, Incomplete expired,
Trialing, Paused, "Scheduled to cancel", "Canceled this period". Product and price filters.
Detail: status, current period, MRR, items table (price, qty, tax rate), discount, trial dates, billing cycle
anchor, payment status (latest invoice), upcoming invoice preview, invoice history, schedule link, metadata,
cancellation details (reason, feedback, comment, canceled_at, cancel_at).
Actions (each state-gated, see section 3.2):
| Action | API | Allowed from |
|--------|-----|--------------|
| Update subscription (items/qty/price/coupon/trial/anchor/proration) | `POST /v1/subscriptions/{id}` | trialing, active, past_due, unpaid (paused: items only) |
| Cancel immediately (+ optional `invoice_now`, `prorate`) | `DELETE /v1/subscriptions/{id}` | any non-terminal |
| Cancel at period end | update `cancel_at_period_end=true` | active, trialing, past_due |
| Cancel on date | update `cancel_at` | same |
| Undo scheduled cancel | update `cancel_at_period_end=false` / `cancel_at=""` | while not yet canceled |
| Pause payment collection | update `pause_collection{behavior,resumes_at}` | active, past_due |
| Resume payment collection | update `pause_collection=""` | when set |
| Pause / Resume subscription (status `paused`) | `POST .../pause`, `.../resume` | active/trialing -> paused; paused -> active |
| End trial now | update `trial_end=now` | trialing |
| Create schedule | `POST /v1/subscription_schedules` `from_subscription` | active |
| Mark first invoice paid (ours) | `POST /v1/invoices/{id}/pay` | incomplete / open invoice |
Cancel dialog fields: when (now / period end / custom date), reason enum
(`cancellation_requested`, `payment_disputed`, `payment_failed`), feedback enum (`customer_service`, `low_quality`,
`missing_features`, `other`, `switched_service`, `too_complex`, `too_expensive`, `unused`), comment.

### 2.3 Invoices
List columns: number, customer, amount due, status badge, due date, created, subscription/"one-off". Filters:
status (draft, open, paid, void, uncollectible, past due = open and due_date < now), collection method, created,
customer, subscription, number search. Tabs/cards on top: "Draft / Outstanding / Past due / Paid" totals.
Detail: lines (price, qty, period, proration flag, discount, tax), subtotal/discounts/tax/total/amount paid/
amount remaining, timeline (created, finalized, sent, payment attempts, paid), payment attempts (failure code and
message), hosted invoice URL, PDF, customer details snapshot (immutable after finalize), metadata.
Actions by status (mirrors Stripe's transition table):
| Status | Action | Endpoint | Result | Event |
|--------|--------|----------|--------|-------|
| draft | edit lines / delete | `DELETE /v1/invoices/{id}` | gone | `invoice.deleted` |
| draft | finalize | `POST /invoices/{id}/finalize` | open | `invoice.finalized` |
| open | mark as paid (ours: report payment) | `POST /invoices/{id}/pay` | paid | `invoice.paid`, `invoice.payment_succeeded` |
| open | report failed payment (ours) | `POST /invoices/{id}/payment_failed` | open | `invoice.payment_failed` |
| open | send / resend | `POST /invoices/{id}/send` | open | `invoice.sent` |
| open | void | `POST /invoices/{id}/void` | void | `invoice.voided` |
| open | mark uncollectible | `POST /invoices/{id}/mark_uncollectible` | uncollectible | `invoice.marked_uncollectible` |
| open/paid | issue credit note | `POST /v1/credit_notes` | - | `credit_note.created` |
| uncollectible | pay | `POST /invoices/{id}/pay` | paid | `invoice.paid` |
| uncollectible | void | `POST /invoices/{id}/void` | void | `invoice.voided` |
| paid | none (no void, no uncollectible) | | | |
| void | terminal | | | |
Rules: only drafts are editable; finalize assigns the number, freezes customer snapshot, sets `hosted_invoice_url`
and `invoice_pdf`. Subscription invoices are created `draft`; Stripe finalizes them automatically about one hour
after the `invoice.created` webhook was acknowledged (delayed up to 72 h if no 2xx). **Ours:** finalize in the same
engine tick as creation unless the account setting `invoice_finalize_delay_minutes` (default 0) is > 0.

### 2.4 Products and prices
Product list: name, pricing summary, created, updated; filters active/archived, type (service/good skipped).
Detail: prices table, metadata, features/entitlements (skip), actions: edit, archive (`active=false`), delete
(only when no prices; else archive), add price. Price list/detail: amount, type, interval, usage type, billing
scheme, lookup_key, active; actions: edit nickname/metadata/lookup_key/`tax_behavior` (amounts are immutable),
archive, set as default price, duplicate. Price with active subscriptions cannot be deleted (only archived).

### 2.5 Coupons and promotion codes
Coupon list: name, id/code, discount (percent or amount+currency), duration, redemptions `n / max`, expires
(`redeem_by`), status (valid / expired / archived). Detail: usage stats, promotion codes, redemptions list
(customers/subscriptions), restrictions (`applies_to.products`, `max_redemptions`, `redeem_by`). Actions: create
(fields: name, id, percent_off|amount_off+currency, duration once|repeating(+duration_in_months)|forever), update
name/metadata only, delete (stops new redemptions; existing discounts keep working), create promotion code
(`code`, `active`, `customer`, `expires_at`, `max_redemptions`, restrictions `first_time_transaction`,
`minimum_amount`+`minimum_amount_currency`). Promotion codes can be deactivated, not deleted.

### 2.6 Webhooks and developers
Developers section (UI knowledge): **Overview** (API request counts, error rate, webhook failure summary),
**API keys** (publishable not needed; secret `sk_`, restricted `rk_` with per-resource none/read/write; reveal once,
roll key with expiry of old key up to 7 days - ours: optional `expires_at`; last used timestamp; delete),
**Webhooks** (endpoints), **Events**, **Logs**, **Workbench**-like tools (skip).
- Webhook endpoints list: URL, description, status (enabled/disabled), listening events count, API version,
  error-rate badge. Detail: signing secret (reveal, roll with delay immediately/1h/24h), events filter, tabs
  "Event deliveries" (event, status `Delivered`/`Failed`/`Pending` with HTTP status, filter by status), per delivery
  the attempts with request body, response body (truncated), next retry time. Actions: edit, disable/enable, delete,
  send test event, **resend** an event to the endpoint (manual resend does not stop automatic retries).
- Events list: type, id, created, "delivered to N endpoints"; filters: type (multi), created range, delivery
  success; detail: JSON payload (`data.object`, `data.previous_attributes`), pending_webhooks count, request id and
  idempotency key that caused it, list of deliveries per endpoint, "Resend".
- Logs: request list with method, path, status code, key used, source IP, duration, time; filters: status
  (2xx/4xx/5xx), method, path, key; detail: request headers (redacted), body, response body, `Request-Id`.
  Retention: Stripe 30 days; ours: 30 days via `billing:prune` command.

---

## 3. State machines (exact rules)

### 3.1 Subscription statuses (Stripe)
`incomplete`, `incomplete_expired`, `trialing`, `active`, `past_due`, `canceled`, `unpaid`, `paused`.
Transitions:
- create with `collection_method=charge_automatically` and `payment_behavior=default_incomplete` (default) and
  first invoice > 0 -> `incomplete`; first invoice paid -> `active`; unpaid after **23 h** -> `incomplete_expired`
  (terminal, invoice voided, no further invoices). A subscription in `incomplete` can only update `metadata`.
- `payment_behavior=allow_incomplete`, and any `collection_method=send_invoice` subscription without a trial ->
  `active` immediately (`error_if_incomplete` rejects the request instead; we do not implement it).
- trial: `trialing` -> `active` at `trial_end` when first invoice is paid; if payment fails -> `past_due` (renewal
  rules); with `trial_settings.end_behavior.missing_payment_method=pause` and no payment method -> `paused`.
  `trial_end=now` ends trial immediately. `trial_will_end` is sent 3 days before trial end (immediately if
  the trial is shorter than 3 days).
- `active` -> `past_due`: latest (or any applicable) invoice unpaid after its payment attempt failed / grace ended.
- `past_due` -> `active`: pay the latest non-void invoice (or, in "all invoices" mode, all applicable invoices) or
  mark it uncollectible manually. Status returns to active regardless of paying before/after due date.
- `past_due` -> `canceled` | `unpaid` | stays `past_due` | `paused` after retries exhausted, per account setting.
- `unpaid`: invoices keep being created but are immediately closed (draft, no collection attempts). Revoke access.
  `unpaid` -> `active` by paying the resolving invoice(s).
- `canceled`: terminal. `auto_advance=false` on unpaid invoices. Only `metadata` and `cancellation_details` updatable.
  `ended_at` set; `customer.subscription.deleted` emitted; reactivation = new subscription.
- `paused` (status): no invoices, no period advance until `resume` (`customer.subscription.paused/resumed`).
  `pause_collection` is different: status unchanged, invoices still generated (draft/uncollectible/void per
  `behavior`), no events `paused/resumed`, only `updated`.
- "send_invoice" subs: initial status `active` (no trial) even if invoice unpaid; `past_due` when invoice not
  paid by `due_date`; then `canceled`/`unpaid` after the additional deadline.
Status resolution setting: `latest_invoice` (default; last non-void invoice decides) vs `all_invoices` (any finalized,
due, unpaid invoice from the last 37 months keeps the sub out of `active`; an uncollectible invoice still blocks only
for reasons `max_payment_attempts` / `payment_not_received`, not `user_forgiven`). Re-evaluated after payment,
payment failure, void, mark_uncollectible.

### 3.2 Invoice statuses
`draft` -> `open` -> `paid` | `void` | `uncollectible`; `uncollectible` -> `paid` | `void`. `paid` and `void` terminal.
Fields: `status`, `paid` (derived), `attempted`, `attempt_count`, `next_payment_attempt`, `auto_advance`,
`amount_due`, `amount_paid`, `amount_remaining`, `due_date` (send_invoice only), `status_transitions{finalized_at,
paid_at, marked_uncollectible_at, voided_at}`, `collection_method`, `billing_reason`
(`subscription_create`, `subscription_cycle`, `subscription_update`, `subscription_threshold`, `manual`, `upcoming`),
`number`, `hosted_invoice_url`, `invoice_pdf`, `last_finalization_error`, `status_details.uncollectible.reason`.
Invoice with total 0 finalizes and goes straight to `paid` (events `invoice.finalized`, `invoice.paid`).

### 3.3 Smart Retries vs custom dunning (what to mimic)
Stripe: default Smart Retries = 8 attempts within 2 weeks (options 1w/2w/3w/1m/2m); custom schedule = up to 3
retries, each N days after the previous. Hard-decline codes (`incorrect_number`, `lost_card`, `pickup_card`,
`stolen_card`, `revocation_of_authorization`, `authentication_required`, ...) keep the schedule but do not charge
until a new payment method appears. Final action after the last retry: cancel | mark unpaid | leave past_due | pause.
`invoice.payment_failed` carries `attempt_count`; `next_payment_attempt` says when the next attempt happens.
Stripe also has `invoice.upcoming` N days before renewal (charge_automatically only; N configurable, default 7),
`invoice.will_be_due`/`invoice.overdue` (X days before/after due, automations), and
**`invoice.payment_attempt_required`** ("payment using a method Stripe cannot process"), which is the closest
Stripe analogue of our `invoice.payment_requested`.

---

## 4. Event types we emit (names follow Stripe; payload = Stripe-style event)

Event envelope: `{id: evt_..., object: "event", api_version, created, type, livemode, pending_webhooks, request:
{id, idempotency_key}, data: {object, previous_attributes?}}`. Events are snapshots at creation time. Delivery order
is not guaranteed; duplicates possible; consumers dedupe on `event.id`. `previous_attributes` is only on `*.updated`
and lists changed top-level keys with their previous values.

Per resource (core set for dashboards/webhooks):
- customer: `customer.created|updated|deleted`; `customer.discount.created|updated|deleted`;
  `customer.subscription.created|updated|deleted|paused|resumed|trial_will_end`
  (`updated` fires for renewals, item/coupon changes, status changes, cancel-at-period-end toggle).
- invoice: `invoice.created|finalized|finalization_failed|paid|payment_succeeded|payment_failed|
  payment_action_required (skip)|upcoming|updated|sent|voided|marked_uncollectible|deleted|overdue|will_be_due|
  overpaid(skip)` plus ours `invoice.payment_requested`. `invoiceitem.created|deleted` (+`updated`).
- catalog: `product.created|updated|deleted`, `price.created|updated|deleted`, `coupon.created|updated|deleted`,
  `promotion_code.created|updated`.
- credit_note: `credit_note.created|updated|voided`.
- schedule: `subscription_schedule.created|updated|released|canceled|completed|aborted|expiring`.
- meters: `billing.meter.created|updated|deactivated|reactivated`.
- test clocks: `test_helpers.test_clock.created|advancing|ready|deleted`.
- checkout/portal: `checkout.session.completed|expired`, `billing_portal.session.created`.
- ours: `payment.succeeded|failed|requires_action`, `webhook_endpoint.created|updated|deleted|disabled`.
Stripe sends `invoice.paid` and `invoice.payment_succeeded` together; both are emitted. Sub-resource events never
trigger the parent's (`customer.subscription.updated` does not emit `customer.updated`).

Delivery facts (Stripe): live mode retries with exponential backoff for up to 3 days; sandbox 3 tries over a few
hours; 2xx = success, anything else (incl. 3xx) = failure; respond fast; manual resend does not cancel automatic
retries; a disabled/deleted endpoint gets no further retries. Signature header:
`Stripe-Signature: t=<unix>,v1=<hex hmac_sha256("<t>.<raw body>", whsec_)>`; test mode additionally sends a bogus
`v0`; ignore non-`v1` schemes; secret roll keeps both secrets valid for up to 24 h; default tolerance 5 minutes; raw
body required. Each endpoint has its own secret (per mode). Stripe lists the IPs it sends from (allowlist option).

---

## 5. Edge cases and gotchas

1. MRR counts `past_due` (not `unpaid`); churn moment for `unpaid` is the transition into `unpaid`.
2. Trial conversion rate may exceed 100% (late conversions); show uncapped.
3. Customer with several subs: churn only when ALL their subs leave MRR; "new" only once ever.
4. Mid-period price change: MRR movement is the delta of normalised monthly values, not proration amounts.
5. Yearly plan of 600 = 50 MRR; `interval_count` divides (every 3 months 300 -> 100 MRR).
6. Discounts toggle is applied at read time from the movement log's `mrr_after`; changing the setting requires
   rebuilding (Stripe applies the change after 24-48 h). We rebuild async via a job and show "recalculating".
7. Pausing collection never changes status; `paused` status removes MRR (not counted) and stops invoices.
8. Void/delete a draft subscription invoice does not change subscription status (void invoices are ignored by
   status resolution).
9. A paid invoice does not necessarily reactivate the sub in `all_invoices` mode.
10. `canceled_at` for `cancel_at_period_end` is the time of the request, `ended_at` the actual end.
11. Subscription `start_date` can be backdated and differ from `created`; metrics use `occurred_at` of the first
    counted transition, not `start_date`.
12. Dashboard filters by status `past_due` should include subs whose invoice is `open` and past `due_date` for
    `send_invoice` collection.
13. List endpoints default `status` filter excludes `canceled` (Stripe: `status=all` includes canceled and
    incomplete_expired).
14. Events with the same `created` second can arrive reordered; order by `id` insertion sequence, not `created`.
15. Test mode and live mode never mix: metrics and exports are per mode; the dashboard toggle changes
    `BillingContext::livemode` for every query.
16. Retention windows: request logs 30 days, events 30 days (Stripe lists events 30 days via API), delivery
    attempts 30 days; invoices/subs forever.

---

## 6. Our adaptation (maps onto docs/PLAN.md)

- **No money movement.** "Revenue/volume" = sum of invoice payments the merchant reported via
  `POST /v1/invoices/{id}/pay` (or provider callback); "refunds" = recorded refund references. No payment-method,
  card, dispute, radar or payout screens. The customer "payment method" column is replaced by `payment_reference`.
- **Tenancy.** Every query in `MetricsService`, snapshot tables, `mrr_movements` and dashboard resources goes through
  `BelongsToAccount` (`account_id` + `livemode`). Dashboard test/live toggle sets `BillingContext`. Snapshot jobs run
  per (account, livemode).
- **Collection model (PLAN 2.3/2.5).** Stripe's `invoice.payment_attempt_required`/`invoice.payment_failed` pair maps
  to our `invoice.payment_requested` (`attempt`, `next_request_at`) repeating every
  `payment_request_interval_hours`; `past_due` begins after `renewal_grace_hours` (default 24) without a report.
  `past_due` stays in MRR (Stripe semantics); `unpaid`/`canceled` from the dunning final action are churn.
  `invoice.overdue` is emitted at the `past_due` transition. `attempt_count` increments on each
  `payment_failed` report AND each unanswered `payment_requested` cycle **[ours]**, so merchants see escalation.
- **Activation (PLAN 2.4).** `incomplete` -> 23 h -> `incomplete_expired` as in Stripe. Metrics: with default
  `active_when=period_start` an `allow_incomplete` sub counts immediately; `default_incomplete` counts only once
  active.
- **Dashboard (M14) scope.** Overview cards + MRR/subscribers/churn charts from `metric_snapshots`; customers,
  subscriptions, invoices, products/prices, coupons/promo codes, events, webhook endpoints (+deliveries, resend,
  rotate), API keys, request logs per section 2. Skipped: Explore drill-down grouping beyond product/price,
  cohort retention heatmap (P2), AR aging (P2, trivial: group open invoices by `due_date` age), CSV prebuilt reports
  (P1: "Customer MRR changes" is just the movement log).
- **Webhooks security (PLAN 2.6)** supersedes Stripe: header `Billing-Signature: t=,v1=`, 300 s tolerance, 24 h
  rotation overlap, per-endpoint secret per mode, SSRF guard, tenant+mode assertion before delivery,
  auto-disable after 3 days of failures with `webhook_endpoint.disabled`.
- **Things we deliberately skip:** entitlements, item-level trial offers, billing thresholds, pending updates,
  Smart Retries ML (we use the fixed `dunning_retry_days` schedule), multi-currency FX adjustment, automations,
  Connect fields (`application_fee_percent`, `transfer_data`, `on_behalf_of`), tax automatic calculation (manual tax
  rates only), managed payments.
