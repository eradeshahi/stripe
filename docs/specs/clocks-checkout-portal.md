# Spec: Test clocks, Checkout Sessions (subscription mode), Customer Portal

Source note: researched from docs.stripe.com (API reference for test clocks, checkout sessions, billing portal
configurations/sessions, event types, test-clock guides; Stripe-Version 2026-10-28). Where a page was only partly
reachable, gaps are filled from prior knowledge and marked `(kb)`.

Legend for field tables: **keep** = implement; **skip** = deliberately omitted (card/tax/Connect/payment-method
details that do not exist in a no-money-movement system).

---

## Part A. Test clocks (module M12)

### A.1 Object `test_helpers.test_clock` (id prefix `clock_`)

| Field | Type | Keep | Notes |
|---|---|---|---|
| id | string | keep | `clock_…` |
| object | string | keep | `"test_helpers.test_clock"` |
| created | timestamp | keep | real (wall-clock) time of creation |
| deletes_after | timestamp | keep | `created + 30 days` (wall-clock); auto-delete job removes the clock and everything attached |
| frozen_time | timestamp | keep | the clock's current simulated "now" (seconds) |
| livemode | bool | keep | always `false`; clocks do not exist in live mode |
| name | string\|null | keep | max 256 chars (kb) |
| status | enum | keep | `ready` \| `advancing` \| `internal_failure` |
| status_details | object | keep | `{advancing: {target_frozen_time: ts}}` while advancing, else `null` (kb) |

### A.2 Endpoints (all under `/v1/test_helpers/test_clocks`, test-mode keys only; live key -> 400 `test_clock_livemode_not_allowed`, our code)

| Method + path | Params | Result |
|---|---|---|
| `POST /test_clocks` | `frozen_time` (timestamp, required), `name` (string, optional) | clock, `status=ready`. `frozen_time` may be in the past or future at creation. Emits `test_helpers.test_clock.created` |
| `GET /test_clocks/{id}` | – | clock |
| `GET /test_clocks` | list params | `{object:"list", data:[clock]}` |
| `POST /test_clocks/{id}/advance` | `frozen_time` (timestamp, required) | clock with `status=advancing`, HTTP 200 returned immediately. Emits `test_helpers.test_clock.advancing` |
| `DELETE /test_clocks/{id}` | – | `{id, object:"test_helpers.test_clock", deleted:true}`. Cascades: attached customers deleted, their subscriptions canceled/removed. Emits `test_helpers.test_clock.deleted` |

Attaching: `POST /v1/customers` accepts `test_clock` (clock id). Only at create time, test mode only. Stripe also
allows `POST /test_clocks` with an existing `customer` (creation-time attach of an existing customer, only if
`frozen_time >= now`, customer under limits). **Skip** existing-customer attach in v1; document as unsupported.
A customer can never be detached from a clock. Subscriptions, invoices, invoice items, schedules, credit notes,
usage of that customer inherit the clock via the customer; they never take a clock id themselves.
Customer object gets a `test_clock` field (id or null, expandable).

### A.3 Rules and limits (exact)

- Time only moves forward: `advance.frozen_time` must be strictly greater than current `frozen_time`, else 400
  `invalid_request_error` param `frozen_time` ("must be after the test clock's current frozen time").
- Max jump per advance: two intervals of the **shortest subscription** in the clock, measured from the current
  `frozen_time` (monthly -> up to ~2 months). Interval = shortest recurring price interval among all
  subscription items/schedule phases. No subscriptions in the clock -> max two years. Beyond -> 400 with param
  `frozen_time`.
- Advance on a clock whose status is not `ready` -> 400 (`test_clock_not_ready`, our code). `internal_failure` is
  terminal: further advance requests fail; only delete works.
- Limits per clock: 3 customers; 3 subscriptions (schedules count) per customer; 10 unattached-to-customer objects
  (invoice items etc., we count orphan objects only if we ever have them: skip). Exceeding -> 400
  `test_clock_limit_exceeded` (our code).
- Auto-delete after 30 days (`deletes_after`).
- List endpoints hide clock-generated data by default: `GET /v1/customers` omits clock customers unless
  `test_clock=<id>` is passed; `GET /v1/invoices`, `/subscriptions`, etc. omit clock objects unless filtered by
  `customer`, `subscription`, or `test_clock`. We apply: every list controller of a clock-aware resource takes
  `test_clock` and excludes clock-attached rows when it is absent and no `customer`/`subscription` filter is given.
  Dashboard defaults to showing everything with a "clock" badge (our choice).
- Objects "live" at the clock's time: object `created` timestamps, `current_period_*`, event `created`, invoice
  `status_transitions.*` for clock customers use the clock's `frozen_time` (during advance: the simulated moment
  being processed), not wall time. Wall time still governs: API key auth, idempotency retention, webhook delivery
  attempts/backoff, request logs.
- Rate-limit gotcha: all API calls on a clocked subscription count against simulated time, so many updates without
  advancing the clock hit per-subscription limits (10 new invoices/min, 20/day, 200 quantity updates/hour).
  We do **not** implement these limits; note only.
- Payment collection is not simulated by the clock in Stripe for some methods (bank debits). Ours: nothing is ever
  collected by the engine, so every clock run produces `invoice.payment_requested` (see Our adaptation).

### A.4 State machine

```
        POST create               POST advance                 engine finished
(none) ------------> ready  ----------------------> advancing ----------------> ready
                       ^                                |  \
                       |                                |   \ unrecoverable error
                       +--------------------------------+    ---> internal_failure (terminal)
any state --DELETE--> (gone)
```

Transitions:
1. `ready -> advancing`: set `status=advancing`, `status_details.advancing.target_frozen_time = frozen_time arg`.
   `frozen_time` itself only moves to the target when the run completes (Stripe returns the OLD frozen_time in the
   advance response; the new value appears when `ready`).
2. `advancing -> ready`: all attached objects processed up to target; `frozen_time = target`; emit
   `test_helpers.test_clock.ready`.
3. `advancing -> internal_failure`: emit `test_helpers.test_clock.internal_failure`.

Events: `test_helpers.test_clock.created|advancing|ready|deleted|internal_failure`; `data.object` = clock.

### A.5 What happens while advancing (Stripe semantics to mimic)

The clock is processed as a time-ordered replay: jumps to each due moment between old and target (trial end,
period end, invoice finalize ~1h after creation, retry times, `trial_will_end` 3 days before trial end, schedule
phase changes, `cancel_at`), runs the normal engine for that moment, and continues until target. Events are emitted
in simulated-time order. Webhook delivery is real-time and asynchronous, so receivers see a burst. Example from
Stripe docs: monthly $50 sub, frozen 1 Jan; advance to 1 Feb creates a draft invoice; advance +1h finalizes and
pays it. Mid-cycle upgrade creates pending proration items that land on the next invoice. Trial: `trial_will_end`
fires 3 days before end (immediately if the trial is shorter than 3 days).

### A.6 Gotchas
- Customers on a clock cannot be created with `test_clock` when it refers to a missing or deleted clock -> 404.
- Deleting a clock deletes customers on it; subsequent GETs on those return 404, not `deleted:true` customers.
- Test-clock events are test-mode events; they only reach test-mode webhook endpoints (PLAN 2.1).
- Advancing with no attached customers is legal (just moves time).

---

## Part B. Checkout Sessions, subscription mode (module M13a)

### B.1 Object `checkout.session` (id prefix `cs_test_` / `cs_live_` + 58 random chars)

Fields we keep (all others in Stripe's object are card/shipping/tax/custom-field/UI specific -> **skip**):

| Field | Type | Notes |
|---|---|---|
| id, object=`checkout.session`, created, livemode, metadata | – | standard |
| mode | enum | `subscription` or `payment` (one-time prices only, see [payment links](../features/payment-links.md#one-time-links)); `setup` -> 400 |
| status | enum | `open` \| `complete` \| `expired` |
| payment_status | enum | `paid` \| `unpaid` \| `no_payment_required` |
| url | string\|null | hosted page URL; null once not `open`; only for `ui_mode=hosted_page` |
| ui_mode | enum | `hosted_page` only in v1 (default). Other values -> 400 |
| success_url | string | required; may contain literal `{CHECKOUT_SESSION_ID}` replaced on redirect |
| cancel_url | string\|null | optional; when set the hosted page shows a back link |
| client_reference_id | string\|null | max 200 |
| customer | string\|null (expandable) | existing customer id, or id of customer created at completion |
| customer_email | string\|null | max 800; used to create the customer when `customer` is absent; prefilled/locked when customer has an email |
| customer_details | object\|null | `{email, name, address, tax_exempt:"none", tax_ids:[]}` snapshot; null until completion |
| line_items | list (expand[]=line_items) | not returned by default |
| subscription | string\|null (expandable) | set at completion |
| invoice | string\|null (expandable) | first invoice, set at completion |
| currency | string | derived from prices; all recurring prices must share currency |
| amount_subtotal, amount_total | int\|null | minor units; total after discounts/tax; `0` for trial |
| total_details | object | `{amount_discount, amount_shipping:0, amount_tax}` |
| discounts | array\|null | `[{coupon, promotion_code}]` applied |
| allow_promotion_codes | bool\|null | shows promo-code input on hosted page |
| payment_method_collection | enum | `always` \| `if_required`; stored but only informative (no card step; see adaptation) |
| subscription_data | (request only; echoed minimal) | see B.3 |
| expires_at | timestamp | default `created + 24h`; request bounds 30 min..24 h |
| after_expiration, recovered_from | skip | |
| locale | enum\|null | keep, string, display only |
| payment_intent, setup_intent, payment_link, shipping_*, tax_id_collection, consent*, custom_fields, custom_text, adaptive_pricing, automatic_tax | skip | |
| automatic_tax | object | emit `{enabled:false,status:null,liability:null}` for shape compatibility |
| billing_address_collection | enum | `auto`\|`required`, keep (controls whether hosted page asks for address) |

### B.2 Endpoints (`/v1/checkout/sessions`)

| Method + path | Notes |
|---|---|
| `POST /checkout/sessions` | create, see params below |
| `GET /checkout/sessions/{id}` | retrieve; `expand[]`: `line_items`, `customer`, `subscription`, `invoice` |
| `GET /checkout/sessions` | list; filters `customer`, `subscription`, `payment_status`, `status` (kb), `created`, `client_reference_id` (kb) |
| `GET /checkout/sessions/{id}/line_items` | list of `{id:"li_…", object:"item", amount_subtotal, amount_total, amount_discount, amount_tax, currency, description, price (expandable), quantity}` |
| `POST /checkout/sessions/{id}/expire` | only when `status=open`, else 400 ("not in an expireable state"). Sets `status=expired`, `url=null`, emits `checkout.session.expired` |

### B.3 Create parameters (mode=subscription)

| Param | Type | Rule |
|---|---|---|
| mode | enum, required | `subscription` |
| line_items[] | array, required | each `{price (id), quantity (int>=1, default 1), adjustable_quantity?{enabled, minimum, maximum}}`. Max 20 recurring-price items plus 20 one-time-price items. One-time prices are charged on the first invoice only. At least one recurring price. `price_data` inline -> skip v1. Metered prices: quantity must be omitted (Stripe rejects quantity on metered) |
| success_url | string | required (hosted); must be a valid URL. Our rule: `https` required in live mode; `http` allowed in test mode for localhost |
| cancel_url | string | optional, same URL rule |
| customer | string | existing customer; else created at completion. Must belong to same account+livemode (404 otherwise) |
| customer_email | string | ignored when `customer` set and valid email present |
| client_reference_id | string | <=200 |
| allow_promotion_codes | bool | cannot be combined with `discounts` (Stripe: either allow input or pass one discount) |
| discounts[] | array (max 1) | `{coupon}` xor `{promotion_code}`; validated now (valid, not expired, applies_to products, restrictions); error 400 code `coupon_expired`/`promotion_code_invalid` etc. |
| subscription_data.trial_period_days | int | >=1 |
| subscription_data.trial_end | timestamp | must be **>= 48 hours** in the future; mutually exclusive with `trial_period_days` |
| subscription_data.trial_settings.end_behavior.missing_payment_method | enum | `cancel` \| `create_invoice` \| `pause`. Required when trial and `payment_method_collection=if_required`. With our adaptation `create_invoice` is the only practical value; accept all three, `pause` maps to our `pause_collection`, `cancel` cancels |
| subscription_data.metadata | map | copied to subscription |
| subscription_data.description | string | <=500 |
| subscription_data.billing_cycle_anchor | timestamp | future; with `proration_behavior` (`create_prorations`\|`none`, default `create_prorations`) controls the stub period |
| subscription_data.default_tax_rates, invoice_settings, on_behalf_of, transfer_data, application_fee_percent, billing_mode, pending_invoice_item_interval | skip (default_tax_rates keep if M2 tax rates exist) |
| payment_method_collection | enum | `always` (default) \| `if_required`; only valid in subscription mode |
| expires_at | timestamp | now+30min .. now+24h |
| locale | enum | display |
| metadata | map | session metadata |
| submit_type | enum | accepted (`auto`,`subscribe`,...), cosmetic |
| currency, shipping_*, tax_id_collection, consent_collection, custom_*, payment_method_types, payment_method_options, ui_mode!=hosted, return_url, redirect_on_completion | rejected or ignored; unknown params -> 400 `parameter_unknown` |

Validation errors (400 `invalid_request_error`, `param` set): missing `success_url`; line item price archived,
inactive product, `one_time` only (no recurring) in subscription mode; mixed recurring currencies, or recurring items with different intervals (Stripe allows the latter only
with flexible billing mode; we require identical `interval` + `interval_count` across recurring items, error
`price_interval_mismatch`); trial params
conflicting; `trial_end` < now+48h; `discounts` with `allow_promotion_codes`.

### B.4 State machine (session)

```
create -> open --(customer completes)--> complete
            \--(expire endpoint | now >= expires_at)--> expired
```
- `open`: `url` present, `payment_status=unpaid` (or `no_payment_required` if the total is 0 and no payment needed,
  e.g. trial).
- `open -> complete`: triggered when the checkout transaction is confirmed. Atomic sequence: resolve/create
  customer -> create subscription (+ items, discounts, trial) -> create first invoice -> set
  `session.subscription`, `session.invoice`, `customer`, `customer_details`, `status=complete`,
  `payment_status`, `url=null` -> emit events (order below). Completion is idempotent per session.
- `payment_status`: `paid` when first invoice paid; `no_payment_required` when total is 0 and the subscription is
  `trialing` ... (Stripe: trial sessions report `paid` once the $0 trial invoice is processed; with
  `payment_method_collection=if_required` and 0 total it reports `no_payment_required`; we follow: trial -> `paid`
  after the $0 invoice is paid-in-full automatically, kb-verified by docs text "for subscriptions with a free
  trial, `paid` indicates the $0 trial invoice has been successfully processed"). `unpaid` while awaiting payment.
- `complete` with `payment_status=unpaid` is possible for delayed methods in Stripe; for us it arises when the
  subscription is created `incomplete` awaiting first-invoice payment (see adaptation).
- `open -> expired`: lazily on read/confirm (`now >= expires_at`) and by scheduler sweep `billing:advance`.
  Emit `checkout.session.expired`. Terminal.
- Terminal sessions cannot be re-opened; `GET` still works.

### B.5 Events
`checkout.session.completed` (when status becomes complete), `checkout.session.expired`,
`checkout.session.async_payment_succeeded` / `checkout.session.async_payment_failed` (delayed methods: payment
arrives/fails after `completed`). `data.object` = the session (no `line_items` unless expanded; Stripe never
includes them in events). Fulfillment guidance: fulfill on `completed` only when `payment_status` is `paid` (or
`no_payment_required`); otherwise wait for `async_payment_succeeded`.

Event order at completion (what a receiver should see): `customer.created` (if new) -> `customer.subscription.created`
-> `invoice.created` -> `invoice.finalized` -> (payment results) `invoice.paid` -> `customer.subscription.updated`
(incomplete->active) -> `checkout.session.completed`. Stripe does not guarantee ordering; document that.

### B.6 Gotchas
- `success_url` is a redirect target: never trust query data on it; `{CHECKOUT_SESSION_ID}` is the only template
  variable. Verify on server by retrieving the session.
- Session `url` is bearer-like: random, unguessable, not enumerable from the id alone.
- `customer_email` locked only when customer already has a valid email.
- Promotion codes limited to first-time customers are invalid for sessions without an existing customer record
  that has prior paid invoices (Stripe: "guest" sessions return invalid for `first_time_transaction`; for us a
  customer created at completion counts as first-time).
- Trial + `allow_promotion_codes` works; discount applies from the first non-zero invoice.
- Session expiry window min 30 min / max 24 h; creating with `expires_at` outside -> 400.
- Duplicate protection: `client_reference_id` is not unique-enforced; idempotency is by `Idempotency-Key`.

---

## Part C. Customer Portal (module M13b)

### C.1 Object `billing_portal.configuration` (id `bpc_`)

| Field | Type | Keep |
|---|---|---|
| id, object=`billing_portal.configuration`, created, updated, livemode, metadata, name (<=256) | – | keep |
| active | bool | keep; inactive configs cannot create sessions; default config cannot be deactivated |
| is_default | bool | keep; exactly one default per account+livemode; auto-created on first use with safe defaults |
| application | string\|null | skip (null) |
| default_return_url | string\|null | keep |
| business_profile | `{headline, privacy_policy_url, terms_of_service_url}` | keep |
| login_page | `{enabled, url}` | **skip** (emit `{enabled:false,url:null}`); passwordless login page out of scope |
| features | object | below |

`features` (keep unless marked):

```
customer_update:        {enabled, allowed_updates[] of address|email|name|phone|shipping|tax_id}
invoice_history:        {enabled}
payment_method_update:  {enabled, payment_method_configuration}   -> SKIP behaviour; always {enabled:false}
subscription_cancel:    {enabled, mode: at_period_end|immediately, proration_behavior: none|create_prorations|always_invoice,
                         cancellation_reason: {enabled, options[] of customer_service|low_quality|missing_features|other|
                         switched_service|too_complex|too_expensive|unused}}
subscription_update:    {enabled, default_allowed_updates[] of price|quantity|promotion_code,
                         products[<=10] {product, prices[], adjustable_quantity{enabled,minimum,maximum}},
                         proration_behavior: none|create_prorations|always_invoice,
                         billing_cycle_anchor: now|unchanged (default unchanged),
                         schedule_at_period_end: {conditions[] of decreasing_item_amount|shortening_interval},
                         trial_update_behavior: continue_trial|end_trial}
subscription_pause:     {enabled, duration{type: indefinite|interval_options, interval_options[]}} -> P2, store only
```

Rules: `proration_behavior=create_prorations` on cancel is only valid with `mode=immediately`; `always_invoice` on
cancel -> 400. If `subscription_update.enabled=true` then `default_allowed_updates` non-empty requires `products`
(for `price`/`quantity` updates, products list required). Default config created with: invoice_history on,
customer_update off, cancel off, update off.

Endpoints: `POST /v1/billing_portal/configurations` (`features` required), `POST …/{id}` update (partial; nested
objects merged), `GET …/{id}`, `GET …` (`active`, `is_default` filters). Events:
`billing_portal.configuration.created|updated`.

### C.2 Object `billing_portal.session` (id `bps_`)

| Field | Type | Notes |
|---|---|---|
| id, object, created, livemode | – | |
| customer | string | required at create; must exist in same account+mode |
| configuration | string (expandable) | defaults to default config |
| return_url | string\|null | session param else config `default_return_url`; shown as "Return to {business}" link |
| locale | enum\|null | display |
| flow | object\|null | resolved `flow_data` (type, after_completion, subscription_* payload) |
| url | string | **short-lived** link (valid ~5 min, single use to establish a portal cookie session) |
| on_behalf_of, after_expiration, customer_account | skip | |

`POST /v1/billing_portal/sessions` params: `customer` (req), `configuration`, `return_url`, `locale`, `flow_data`.
Event: `billing_portal.session.created`. No retrieve/list in Stripe (create-only); we add no extras.

`flow_data` (deep links):
- `type` enum: `subscription_cancel` | `subscription_update` | `subscription_update_confirm` |
  `payment_method_update` (skip, 400) | `customer_update` | `subscription_pause` (P2, 400 in v1).
- `after_completion`: `{type: hosted_confirmation|portal_homepage|redirect, hosted_confirmation{custom_message<=500}, redirect{return_url}}`.
- `subscription_cancel{subscription (req), retention{type:"coupon_offer", coupon_offer{coupon}}}` -> retention offer
  is P2 (accept, store, apply coupon if customer accepts).
- `subscription_update{subscription}`; `subscription_update_confirm{subscription, items[1]{id, price?, quantity?},
  discounts[]{coupon|promotion_code}}` - price must be in config `subscription_update.products`.
- Flow requires the matching feature enabled in the config (else 400 `portal_feature_disabled`, our code) and the
  subscription must belong to `customer` (404 otherwise).

### C.3 What the portal does (hosted pages we build)

1. Home: customer name/email, active subscriptions (plan, status, next renewal, cancel-at date), [Update plan],
   [Cancel plan], promotion code box if allowed, invoice history (if enabled: number, date, amount, status,
   hosted invoice link / PDF), unpaid open invoice banner with **Pay now** (our M13 addition: redirects to
   hosted invoice / PaymentProvider).
2. Cancel (feature `subscription_cancel`): `at_period_end` -> set `cancel_at_period_end=true` (emit
   `customer.subscription.updated`); `immediately` -> cancel now (prorations per config; emit
   `customer.subscription.deleted`). Cancellation feedback saved on the subscription `cancellation_details`:
   `{reason: cancellation_requested, feedback: <one of options>, comment}`. A canceled-at-period-end subscription
   shows **Don't cancel** (renew) which clears `cancel_at_period_end`.
3. Update (feature `subscription_update`): list only prices from `products`; quantity adjust bounded by
   `adjustable_quantity`; applies via the same service as `POST /v1/subscriptions/{id}` with config's
   `proration_behavior` and `billing_cycle_anchor`; if a `schedule_at_period_end` condition is true, the change is
   scheduled for period end (creates a subscription schedule with a second phase) instead of immediate. Subscriptions
   with multiple items are not updatable via portal. Trialing subs obey `trial_update_behavior`
   (`end_trial` may fire `trial_will_end` immediately).
4. Customer update (feature `customer_update`): email/name/phone/address/shipping/tax_id per `allowed_updates`.
5. Payment-method pages: **not built**.

Portal-originated changes produce the normal domain events (`customer.subscription.updated|deleted`,
`customer.updated`, `invoice.*`); there is no portal-specific event beyond `billing_portal.*` for config/session.
Customer-authenticated actions are recorded in the audit log with actor `portal:<customer_id>`.

### C.4 Gotchas
- Portal sessions authenticate the customer entirely by the URL secret: treat as bearer credential, short TTL, no
  logging of the URL, not returned by list endpoints.
- Config must be saved before a session can use it; deleting products/prices later makes them unselectable (filter).
- Proration `always_invoice` on update creates an invoice immediately -> in our model this emits
  `invoice.payment_requested` rather than charging.
- `return_url` / `after_completion.redirect.return_url` are caller-supplied: https-only in live mode; no open
  redirect to other schemes.
- Default config cannot be deleted/deactivated; there is no delete endpoint (`active=false` instead).

---

## Part D. Our adaptation (maps onto docs/PLAN.md)

### D.1 Cross-cutting
- Every new table carries `account_id` + `livemode` and uses `BelongsToAccount`; ids via `HasPrefixedId`
  (`clock_`, `cs_`, `bpc_`, `bps_`, `li_`). Events through `EventRecorder`; webhook delivery per PLAN 2.6.
- Clocks and `test_helpers.*` events exist only with `livemode=false`; routes under `routes/api/test_clocks.php`,
  `routes/api/checkout.php`, `routes/api/portal.php`. Hosted pages are web routes (`/c/pay/{token}`, `/p/{token}`),
  not API; they resolve account/mode from the stored session, never from the request.

### D.2 Clocks and the engine (M12 + M9)
- `Clock::now(?Customer $c)` returns `$c->test_clock->frozen_time` when attached, else `now()`. **All** engine,
  invoice, subscription and event timestamp code for customer-owned objects must call it; no raw `now()` in domain
  services (M0/M9 owners enforce).
- `billing:advance` (every minute) processes non-clock work at wall time and **skips** clock customers. Clock work
  runs only inside the `AdvanceTestClock` queue job.
- `advance`: validate (forward only, <= 2 shortest intervals or 2 years), set `status=advancing`, dispatch job
  (synchronous in tests). Job loop: collect due moments strictly <= target across attached customers (trial end,
  `trial_will_end` at end-3d, period end, invoice finalize time, grace-window end, payment request re-emits every
  `payment_request_interval_hours`, dunning retry days, `cancel_at`, schedule phases, checkout/portal not
  applicable), process in order setting the clock's working "now" to each moment, run engine, repeat until none
  left, then `frozen_time=target`, `status=ready`, emit `ready`. Exception -> `internal_failure`.
- Money: engine never collects. During a clock run, renewal invoices open and `invoice.payment_requested` events
  are emitted with simulated `created`; to continue the scenario the tester calls `POST /v1/invoices/{id}/pay`
  (with `paid_at` defaulting to the clock time for clock customers) or `/payment_failed`, then advances again.
  Grace/past_due/unpaid/cancel transitions therefore follow PLAN 2.5 exactly in simulated time.
  Optional dashboard helper: "Simulate: pay all open invoices" button (test mode only) that calls the same pay
  service. Do not add a magic auto-pay in the API.
- Webhooks emitted during a clock run are real-time deliveries; endpoints get bursts. Event `created` is simulated
  time; `Billing-Signature` timestamp `t` is always real wall time (replay window uses wall time).
- 30-day auto-delete via scheduled command `billing:purge-clocks`; delete cascade removes customers + dependents
  (soft-delete not needed; test data only).
- Limits implemented: customers per clock from `billing.test_clocks.max_customers` (default 100, Stripe: 3), 3 subscriptions+schedules per customer, forward-only, two-interval cap.
  Existing-customer attach and rate limits skipped.
- List filtering via `test_clock` param on customers/subscriptions/invoices/payments/events lists.

### D.3 Checkout (M13a)
- No card entry. The hosted page (`url = {app_url}/c/pay/{cs_id}?s={random secret}`; secret stored hashed) shows
  line items, trial info, promo code input (if `allow_promotion_codes`), email input (if no email), billing address
  (if required), and a Subscribe button. Submitting runs completion:
  1. create customer if needed (email from page/`customer_email`),
  2. create the subscription via the same service as `POST /v1/subscriptions` with `payment_behavior=default_incomplete`
     (PLAN 2.4) unless trial/zero total,
  3. create + finalize first invoice,
  4. total 0 (trial or 100% discount): invoice auto-closed as paid, subscription `trialing`/`active`,
     `payment_status=paid` (trial) or `no_payment_required` (`payment_method_collection=if_required` and 0 due);
     redirect to `success_url` immediately,
  5. total > 0: collection method `charge_automatically` (merchant-collected) -> session becomes `complete` with
     `payment_status=unpaid`, subscription `incomplete`, emit `invoice.payment_requested`; the page does not redirect
     yet: it shows a "waiting for payment" screen that polls until the merchant reports payment (`POST /v1/invoices/{id}/pay`) or provider callback arrives, then
     redirects to `success_url` with `{CHECKOUT_SESSION_ID}`; 23h unpaid -> subscription `incomplete_expired` and
     session stays `complete`/`unpaid` (invoice voided). If a `PaymentProvider` driver is configured on the account
     the Subscribe button redirects to the provider's hosted payment page; the provider callback marks the invoice
     paid, then the session redirect happens. `payment_status` flips `unpaid -> paid` and
     `checkout.session.async_payment_succeeded` is emitted (maps to Stripe's delayed-method path);
     failure emits `checkout.session.async_payment_failed`.
  Decision: `checkout.session.completed` is emitted at step 3-5 (session confirmed), `payment_status` tells
  receivers whether to fulfill; this mirrors Stripe's async flow and is the only consistent option when payment is
  reported by the merchant.
- Expiry sweep inside `billing:advance`; expired sessions emit `checkout.session.expired`.
- Account-level guard: `success_url`/`cancel_url` host must be in the account's `allowed_redirect_hosts`
  (billing settings; empty = any https host in live, any host in test) so an attacker with a leaked secret key cannot
  craft phishing redirects on our domain. Same list guards portal `return_url`.
- Promo/coupon validation reuses M3 services (`CouponValidator`), applied to the subscription as discount.
- Line items are snapshotted on the session (`checkout_session_items`: price_id, product name, unit_amount,
  quantity, currency) so later price edits don't change an open session.
- Not built: `payment`/`setup` modes, embedded/elements UI, tax collection, shipping, custom fields, consent,
  adaptive pricing, `payment_method_collection` card step.

### D.4 Portal (M13b)
- Per-account default configuration auto-created (invoice history on, rest off). Dashboard page edits it; API CRUD
  as in C.1.
- Session `url = {app_url}/p/{bps_secret}`; secret stored hashed, TTL 5 minutes to first open; first open sets a
  signed, HttpOnly, SameSite=Lax cookie bound to the session id with 60 min lifetime; the URL then 410s. Portal
  routes are tenancy-scoped from the session row only.
- Actions call existing services: `SubscriptionService::cancel/update`, `InvoiceService::pay-link`, `CustomerService`.
  Pay now on an open invoice: send to hosted invoice page / provider, never collect in portal.
- Subscription update uses Stripe-compatible parameters internally (`items`, `proration_behavior`,
  `billing_cycle_anchor`); schedule-at-period-end condition evaluation implemented for both condition types.
- Test mode: a clocked customer's portal operates on simulated time through `Clock::now`.
- Payment-method update, pause flow, login page, retention coupon offers, locale beyond `en` strings: P2/skip.

### D.5 Events added to the PLAN catalog
`checkout.session.completed|expired|async_payment_succeeded|async_payment_failed`,
`billing_portal.configuration.created|updated`, `billing_portal.session.created`,
`test_helpers.test_clock.created|advancing|ready|deleted|internal_failure`
(PLAN section 4 lists only `...advanced`; use Stripe's real names above instead).

### D.6 Suggested tests (lean)
1. Clock: create customer on clock, subscribe, advance one period -> renewal invoice open, `payment_requested`
   emitted, clock `ready`; advance past grace without pay -> `past_due`.
2. Clock guards: backward advance rejected; > 2 intervals rejected; delete cascades.
3. Checkout: trial session completes -> `trialing` sub, `paid`, events order; priced session -> sub `incomplete`,
   `pay` call -> `active`, `async_payment_succeeded`; expired session cannot complete.
4. Portal: cancel at period end via session + cookie flow; update price limited to configured products; expired
   or reused portal URL -> 410; cross-account customer -> 404.
