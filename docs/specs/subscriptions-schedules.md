# Spec: Subscriptions (M6) and Subscription Schedules (M7)

Source: docs.stripe.com (API reference for subscriptions and subscription_schedules, billing guides for trials, billing
cycle, prorations, pause-payment, subscription-schedules; fetched live, API version 2026-10-28.endive). Where Stripe docs
were silent or ambiguous the rule below is marked **[decision]** and is what we implement. Newer Stripe features that
we skip are listed in section 9.

Conventions follow PLAN.md section 2: ids with prefix, `object`, unix seconds, integer minor units, `metadata`,
`livemode`, list objects, expandable fields, `account_id` + `livemode` on every row. We implement Stripe's **classic**
billing mode only (period fields on the subscription, not per item; report `billing_mode: {"type":"classic"}`).

---

## 1. Subscription object

`id` `sub_…`, `object: "subscription"`.

| Field | Type | Keep | Notes |
|---|---|---|---|
| customer | string (cus_) expandable | yes | immutable |
| status | enum | yes | see 3 |
| status_details | object\|null | no | skip |
| currency | string | yes | taken from prices; all items same currency |
| collection_method | `charge_automatically`\|`send_invoice` | yes | default `charge_automatically` |
| days_until_due | int\|null | yes | required when `send_invoice`; null otherwise |
| default_payment_method | string\|null | yes | opaque merchant reference (we never validate against a vault). **[decision]** counts as "payment method present" for trial end behavior |
| default_tax_rates | array of txr_ | yes | applied to items without `tax_rates` |
| description | string\|null | yes | max 500 |
| metadata | map | yes | PLAN limits |
| items | list of subscription_item | yes | 1..20, see 2 |
| latest_invoice | string (in_) expandable | yes | most recent invoice of any billing_reason |
| discounts | array of di_ (expandable) | yes | subscription-level; item discounts apply first |
| start_date | ts | yes | may be backdated |
| created | ts | yes | request time |
| current_period_start / current_period_end | ts | yes | classic mode; also mirrored on each item |
| billing_cycle_anchor | ts | yes | |
| billing_cycle_anchor_config | object\|null | yes | `{day_of_month, month?, hour, minute, second}` |
| trial_start / trial_end | ts\|null | yes | |
| trial_settings | `{end_behavior:{missing_payment_method: create_invoice\|cancel\|pause, billing_cycle_anchor: now\|unchanged}}` | yes | defaults `create_invoice`, `now` |
| cancel_at | ts\|null | yes | |
| cancel_at_period_end | bool | yes | |
| canceled_at | ts\|null | yes | time of the cancel request (or of the latest update that set cancel_at_period_end) |
| ended_at | ts\|null | yes | set when status becomes `canceled` or `incomplete_expired` |
| cancellation_details | `{reason: cancellation_requested\|payment_failed\|payment_disputed\|null, comment, feedback}` | yes | feedback enum: customer_service, low_quality, missing_features, other, switched_service, too_complex, too_expensive, unused. We emit reasons `cancellation_requested` and `payment_failed` only |
| pause_collection | `{behavior, resumes_at}`\|null | yes | see 5 |
| schedule | string (sub_sched_)\|null expandable | yes | |
| test_clock | string\|null | yes | M12 |
| billing_mode | object | yes | constant classic |
| automatic_tax | `{enabled:false}` | stub | always false |
| next_pending_invoice_item_invoice, pending_invoice_item_interval | | no | skip, pending items go on the next invoice |
| application*, on_behalf_of, transfer_data, payment_settings, pending_setup_intent, pending_update, default_source, billing_thresholds, billing_schedules, managed_payments, presentment_details | | no | no money movement / Connect |

Internal-only columns we add: `incomplete_expires_at`, `trial_will_end_sent_at`, `grace_ends_at`, `last_period_rolled_at`,
`pending_cancel_proration` flag if needed by the engine. Not serialized.

## 2. Subscription item

`id` `si_…`, `object: "subscription_item"`, `created`, `subscription`, `price` (full price object, expandable not
needed), `plan` (legacy mirror of price; **[decision]** include a minimal `plan` object: id, amount, currency, interval,
interval_count, usage_type, product), `quantity` (int, null for metered), `metadata`, `tax_rates`, `discounts`,
`current_period_start/end`. Skip `billing_thresholds`, `current_trial`.

Rules
- Max 20 items. The same price may not appear twice (400 `invalid_request_error`, param `items`).
- All items must share `currency` and the same (`recurring.interval`, `interval_count`) in classic mode (400).
- One-time prices are not allowed in `items` (use `add_invoice_items`).
- Metered prices (`usage_type=metered`): `quantity` must be omitted; never prorated; billed in arrears from meter usage.
- Cannot delete every item (400); cancel the subscription instead.
- `quantity` default 1, min 0. A quantity-0 item stays on the sub and bills 0.

Endpoints (`/v1/subscription_items`): `POST` (needs `subscription`, `price`, optional `quantity`, `proration_behavior`,
`proration_date`, `payment_behavior`, `metadata`, `tax_rates`), `GET /{id}`, `POST /{id}` (price, quantity, metadata,
tax_rates, proration_*), `DELETE /{id}` (`proration_behavior`, `proration_date`, `clear_usage`), `GET` list (filter
`subscription` required). All of them are thin wrappers over the same `SubscriptionUpdater` used by
`POST /v1/subscriptions/{id}` so rules (proration, events) live in one place.

## 3. Status state machine

Statuses: `incomplete`, `incomplete_expired`, `trialing`, `active`, `past_due`, `unpaid`, `canceled`, `paused`.
Terminal: `canceled`, `incomplete_expired`.

| From | To | Trigger | Events |
|---|---|---|---|
| (create) | `trialing` | trial_end/trial_period_days/trial_from_plan in the future | created |
| (create) | `incomplete` | `charge_automatically` + `payment_behavior=default_incomplete` and first invoice total > 0 | created, invoice.* |
| (create) | `active` | `allow_incomplete`, or first invoice total = 0 (paid at once), or `send_invoice` (always active) | created |
| `incomplete` | `active` | first invoice paid (report API or provider callback) | updated |
| `incomplete` | `incomplete_expired` | `now >= created + 23h` and invoice not paid; invoice voided; set `ended_at` | updated, invoice.voided |
| `incomplete` | `canceled` | DELETE | deleted |
| `trialing` | `active` | `now >= trial_end`; period starts at trial_end, renewal invoice created | updated |
| `trialing` | `canceled` | trial end + `missing_payment_method=cancel` and no payment method | deleted |
| `trialing` | `paused` | trial end + `missing_payment_method=pause` and no payment method | updated, paused |
| `active` | `past_due` | invoice unpaid after grace window (PLAN 2.5); for `send_invoice`: `due_date` passed | updated, invoice.overdue |
| `past_due` | `active` | the overdue invoice is paid and no other open invoice of this sub is past due | updated |
| `past_due` | `canceled`/`unpaid` | dunning final action (M9 setting) | deleted / updated |
| `unpaid` | `active` | latest invoice paid after merchant report | updated |
| `active`/`trialing`/`past_due`/`unpaid`/`paused` | `canceled` | DELETE, `cancel_at` reached, period end with `cancel_at_period_end`, schedule cancel | deleted |
| `paused` | `trialing`/`active` | `POST /resume` | updated, resumed |

Notes
- `paused` (status) is distinct from `pause_collection`. **[owner decision]** A `paused` subscription is frozen until
  resumed: no period rolls, invoices, `invoice.upcoming`, `trial_will_end` or schedule phase steps, and its open
  invoices stop collection (`invoices.collection_paused_at`; no requests, escalation, dunning, final action or customer
  emails). Reached via trial end (above, no credit) or `POST /v1/subscriptions/{id}/pause` (only from
  `active`/`trialing`; params `proration_behavior` create_prorations|none, `resumes_at`). Pausing credits the unused
  rest of an invoiced period (pending proration, `metadata.source=pause`, full-interval rate for stub periods) for the
  first invoice after resume. Legacy usage records are rejected while paused; meter events are accepted but never
  billed for the paused time (metered usage up to `paused_at` goes on the resume invoice). A `cancel_at` still ends a
  paused subscription; a DELETE keeps the pause credit only with `prorate=true`. Resume moves subscription- and
  item-level repeating coupon ends and the schedule's unfinished phases by the paused time, re-anchors
  `cancel_at_period_end` to the new period and recomputes a `cancel_at` credit (the pause credit replaced it).
- `unpaid` **[decision]**: periods keep rolling but each new invoice is finalized with `auto_advance=false` and no
  `payment_requested` webhooks; the merchant can still report payment for any of them.
- A subscription in `incomplete` accepts only `metadata`, `description`, `default_payment_method` updates and DELETE;
  anything else is 400 `subscription_incomplete`.
- `canceled`/`incomplete_expired` subscriptions are read-only (400 on update), except `metadata` is also frozen.
- Every status change goes through `SubscriptionStateMachine::transition()` which validates the table above and
  records the event with `previous_attributes`.

## 4. Create — `POST /v1/subscriptions`

Parameters: `customer`* , `items[]`* (price, quantity, metadata, tax_rates, discounts), `collection_method`,
`days_until_due`, `payment_behavior`, `proration_behavior`, `billing_cycle_anchor`, `billing_cycle_anchor_config`,
`backdate_start_date`, `cancel_at`, `cancel_at_period_end`, `trial_end`, `trial_period_days`, `trial_from_plan`,
`trial_settings`, `default_payment_method`, `default_tax_rates`, `description`, `discounts[]` (`coupon`,
`promotion_code`, `discount`), `add_invoice_items[]` (price, quantity, tax_rates, max 20), `pause_collection`,
`metadata`, `currency`, `off_session` (accepted, ignored), `expand`.

Validation
- Customer ≤ 500 non-ended subscriptions. Customer and all prices belong to the same account+livemode (404 otherwise).
- `discounts` omitted/empty → inherit the customer's discount. Explicit empty string → none.
- `trial_end`, `trial_period_days`, `trial_from_plan` are mutually exclusive. `trial_end` is `"now"` or a ts in the
  future, at most 2 years after the anchor. `trial_period_days` is an int in 1..730. `trial_from_plan` uses the largest
  `recurring.trial_period_days` among items.
- `billing_cycle_anchor` (ts) must be in the future and at most one interval after now/trial end; mutually exclusive
  with `billing_cycle_anchor_config` (monthly/yearly prices only; `day_of_month` 1..31, `month` 1..12 yearly only).
- `backdate_start_date` must be in the past, not combinable with `billing_cycle_anchor_config`.
- `payment_behavior`: `default_incomplete` (default, per PLAN 2.4) | `allow_incomplete`. `error_if_incomplete` and
  `pending_if_incomplete` → 400 `parameter_unsupported` because payment results are asynchronous merchant reports.
- `proration_behavior` here only governs the partial period created by anchor/backdating: `create_prorations`
  (default) | `none`. `always_invoice` → 400.
- `send_invoice` requires `days_until_due` (400 `parameter_missing` otherwise); `days_until_due` with
  `charge_automatically` → 400.
- `cancel_at` must be in the future. `cancel_at` and `cancel_at_period_end=true` are mutually exclusive.

Creation algorithm (`SubscriptionCreator`)
1. `start = backdate_start_date ?? now`.
2. Determine `trial_end` (null | ts). If a trial exists: status `trialing`, anchor = trial_end unless a
   `billing_cycle_anchor` given (then the anchor must be ≥ trial_end; first paid period is a prorated stub from
   trial_end to the next anchor, as in Stripe).
3. No trial and no anchor: anchor = start; `current_period = [start, start + interval]`; first invoice is the full period
   (non-proration lines).
4. No trial and anchor given/computed: `current_period = [now, anchor]` is a stub; the first invoice charges the stub
   prorated by seconds (`proration=true` lines) unless `proration_behavior=none`, in which case the stub is free and no
   invoice is generated until `anchor`. The next full period starts at `anchor`.
5. Backdating: the first invoice contains lines for `[start, now]` (full periods elapsed as normal lines, remainder as
   proration lines); periods already elapsed are never re-invoiced later.
6. Trial: create a $0 invoice for the trial (`billing_reason=subscription_create`, paid immediately, no webhook for
   payment_requested). At `trial_end` the engine takes over (section 6).
7. First invoice: created and finalized in the same request (items, add_invoice_items, pending items, discounts, tax).
   If total = 0 it is paid immediately and the sub is `active`/`trialing`. Else, `default_incomplete`: status
   `incomplete`, invoice `open`, `incomplete_expires_at = now + 23h`; `allow_incomplete`: status `active`, invoice `open`.
   Either way emit `invoice.payment_requested` (attempt 1) unless `collection_method=send_invoice`
   (then `due_date = now + days_until_due`, no auto requests; customer pays the hosted invoice).
8. `pause_collection` at creation is allowed; it applies to invoices from the next period on (the first invoice is
   still produced normally unless trial).
9. Emit order: `customer.subscription.created`, `invoice.created`, `invoice.finalized`, `invoice.payment_requested`.

## 5. Update — `POST /v1/subscriptions/{id}`

Parameters: everything from create except `customer`, `backdate_start_date`, `billing_cycle_anchor_config`, plus
`proration_date`, `cancellation_details`, and `items[]` entries with `id`/`deleted`/`clear_usage`. `billing_cycle_anchor`
on update is `"now"` or `"unchanged"` (also accept `billing_cycle_anchor[type]`).

### 5.1 Items

`items[]` is a diff, not a replacement: an entry with `id` updates that item (`price`, `quantity`, `metadata`,
`tax_rates`, `discounts`) or removes it (`deleted=true`, optional `clear_usage=true` for metered); an entry without `id`
and with `price` adds an item. Items not mentioned are untouched. Passing the same price as an existing item without
`id` → 400. Switching `price` on an item keeps the `si_` id.

### 5.2 Proration (`proration_behavior`, `proration_date`)

Values: `create_prorations` (default) | `always_invoice` | `none`. Prorations are generated only for changes that alter
the billable amount of the current period: add/remove item, price change, quantity change (licensed only), setting a
trial on a paid sub, resetting the anchor, `cancel_at` before period end, interval change. Metadata, discounts,
`cancel_at_period_end`, `pause_collection`, `add_invoice_items`, collection settings never prorate.

Math (per second, **[decision]** rounding half away from zero per line, in minor units):
```
t       = proration_date ?? now          // must satisfy period_start <= t <= period_end, else 400
frac    = (period_end - t) / (period_end - period_start)
credit  = -round(old_period_amount * frac)       // old_period_amount = what that item was billed for the full period
debit   =  round(new_period_amount * frac)
```
- `old_period_amount` / `new_period_amount` are computed with the item's price schema (per_unit, tiered,
  transform_quantity) for the full period, after item/subscription discounts (Stripe prorates on the discounted amount).
- Lines are pending invoice items with `proration=true`, `discountable=false`, `subscription`, `subscription_item`,
  `period={start:t,end:period_end}`, descriptions "Unused time on N × Product after DD Mon YYYY" and "Remaining time on
  N × Product after DD Mon YYYY". Credit and debit are separate lines.
- A quantity change creates one credit line (old qty) and one debit line (new qty). A newly added item creates only a
  debit line; a removed item only a credit line.
- Unpaid current invoice is **not** considered (Stripe documents that customers may be credited for unpaid time; advise
  `proration_behavior=none` in docs).
- `create_prorations`: items stay pending, swept into the next invoice (renewal or manual). Exception: **immediate
  invoice** is always forced (even with `create_prorations`) when the interval changes, the sub moves from
  all-zero-amount to paid, or a trial starts or ends via update. In those cases the anchor resets to `t` and a new
  period starts.
- `always_invoice`: create prorations then create+finalize an invoice now (`billing_reason=subscription_update`)
  containing the pending items; emit `payment_requested`.
- `none`: no proration lines; the next renewal charges the new price in full. Interval change with `none`: no credit, anchor
  still resets, full new-interval charge now.
- Total of an `always_invoice` update can be negative: the invoice is finalized and paid by crediting the customer balance
  (customer_balance_transaction), never refunded.
- Pass `proration_date` equal to the one used in `invoices/create_preview` to reproduce a preview exactly.

### 5.3 Billing cycle anchor

- Anchor fixes day-of-week (week), day-of-month (month, year), month (year), in UTC.
- Period arithmetic (`BillingCycle::addInterval(anchor, n)`): compute the n-th boundary from the **anchor** not from the
  previous boundary, clamp day to month length (anchor Jan 31 → Feb 28/29, Mar 31, Apr 30…). This avoids drift.
- `billing_cycle_anchor_config` computes the anchor as the next occurrence of day_of_month/hour/minute/second (UTC); a
  multi-month interval can put the anchor more than one period ahead, in which case a prorated stub period precedes it.
- Update `billing_cycle_anchor=now`: new period `[now, now+interval]`, anchor = now, credit lines for unused time of the
  old period (per 5.2) plus a full-period debit line for the new period, invoice created and finalized immediately.
  With `proration_behavior=none` there is no credit. The invoice is `billing_reason=subscription_update`.
- `unchanged`: no-op (explicit default).
- Implicit anchor resets: interval change → `now`; adding a trial → `trial_end`; `cancel_at` earlier than the next renewal
  → anchor set to `cancel_at` for the final stub period.
- Trial end with `trial_settings.end_behavior.billing_cycle_anchor`: `now` (default) → period `[trial_end, +interval]` full
  charge; `unchanged` → keep the original anchor, charge a prorated stub from `trial_end` to the next anchor.

### 5.4 Trials on update

- `trial_end=<ts>` on an active sub: status `trialing`, `trial_start=now`, anchor = `trial_end`, current period becomes
  `[now, trial_end]`. Unused paid time is credited (proration lines on the trial invoice, which is therefore usually
  negative/zero) unless `proration_behavior=none`. Negative trial invoice → customer balance credit.
- `trial_end=now`: ends the trial immediately: status `active` (if invoice unpaid, the grace rules in 6.2 apply),
  `trial_end=now`, anchor = now, new period `[now, now+interval]`, invoice for the full period created immediately,
  `payment_requested` emitted. No effect (400) on a sub that is not `trialing`.
- Changing `trial_end` while `trialing` moves the end (earlier or later; later ≤ 2 years from the anchor), re-arms
  `trial_will_end`.
- `trial_end` cannot be set on `canceled`, `incomplete*`, `past_due`, `unpaid` subs (400).
- Usage on metered items during a trial is ignored (not invoiced). **[decision]**

### 5.5 Cancellation parameters

- `cancel_at_period_end=true`: `cancel_at = current_period_end`, `canceled_at = now`; status stays. `false` clears both.
  Emits `customer.subscription.updated`. At period end the engine cancels (no renewal licensed invoice, but a final
  invoice is produced if there is unbilled metered usage or pending items).
- `cancel_at=<ts>|min_period_end|max_period_end` (`max_billed_until` treated as `max_period_end` in classic mode).
  Must be future; clears `cancel_at_period_end` (and vice versa), `cancel_at=""` clears.
  - `cancel_at` ≤ `current_period_end` and before: **[decision]** anchor moves to `cancel_at`, and with
    `create_prorations`/`always_invoice` a credit line for `[cancel_at, period_end]` is added to pending items; the final
    invoice is produced when the sub cancels at `cancel_at`. `none` leaves the full period paid.
  - `cancel_at` in a later period: the renewal invoice for the last period covers only `[period_start, cancel_at]`
    prorated (lines marked proration) and `proration_behavior=none` is rejected (400), as in Stripe.
- `cancellation_details[comment|feedback]` stored when provided (also usable on DELETE).

### 5.6 `pause_collection`

`pause_collection={behavior: keep_as_draft|mark_uncollectible|void, resumes_at?: ts}`. Status is unchanged. Rules:
- Behavior applies to invoices **created while paused** (renewal and proration invoices). **[owner decision, differs
  from Stripe]** Already-open invoices are frozen too (no requests or dunning, `request_payment` is `409`); when the
  pause ends their grace/request/dunning times (and `send_invoice` due date) are shifted by the frozen time.
  - `keep_as_draft`: invoice stays `draft`, `auto_advance=false`. Merchant can finalize later (invoices API).
  - `mark_uncollectible`: customer balance is applied first; if fully covered → `paid`, else finalized then
    `uncollectible`.
  - `void`: finalized then `void`; no ledger record.
- No `payment_requested`, no overdue/dunning, no `invoice.payment_failed` for those invoices.
- Periods keep rolling (usage is billed in arrears and flows through the chosen behavior).
- `resumes_at` must be in the future. The engine clears `pause_collection` at `resumes_at` and emits
  `customer.subscription.updated` (not `resumed`; that event is reserved for `status=paused`).
- Clear manually with `pause_collection=""` (or `pause_collection[behavior]=""`).
- Pause + schedule: phase transitions do not clear `pause_collection`; scheduled updates still run.
- `mark_uncollectible`/`void` invoices still generate `invoice.created`, `invoice.finalized`, `invoice.marked_uncollectible`
  or `invoice.voided` events (Stripe suppresses upcoming/payment webhooks only).

### 5.7 Other updates

- `collection_method` switch: `charge_automatically`→`send_invoice` requires `days_until_due`; applies to future invoices;
  open invoices keep their original method.
- `default_tax_rates`, `description`, `metadata` (merge semantics, empty value unsets key), `discounts` (non-empty array
  replaces; `""` clears; `[]` or omitted leaves), `add_invoice_items` (adds pending items for the next invoice, or the one this update creates).
- `payment_behavior` on update: `allow_incomplete` (default) or `default_incomplete` (**[decision]** means: the invoice
  from this update is finalized but `auto_advance=false`, no automatic `payment_requested`). `error_if_incomplete`,
  `pending_if_incomplete` → 400. Update never moves status to `incomplete`.
- Any update on a schedule-managed subscription is restricted, see 8.5.

## 6. Lifecycle engine hooks (what `billing:advance` must do for subscriptions)

Order per subscription each minute (idempotent; guarded by row lock + `last_advanced_at`; uses clock of test clock):

1. `incomplete` and `now >= incomplete_expires_at` → `incomplete_expired`, void invoice.
2. `pause_collection.resumes_at <= now` → clear.
3. `trialing`: emit `trial_will_end` once when `now >= trial_end - 3d` (account setting `trial_will_end_days`; if the trial
   is shorter, emit on creation); at `now >= trial_end` execute trial-end (5.3, 4): if no payment method and sub has
   no `default_payment_method` and customer has no `invoice_settings.default_payment_method` → apply `missing_payment_method`
   (`cancel` → canceled; `pause` → `paused`; `create_invoice` → continue). Else → `active`, create renewal invoice at the
   new period.
4. `status in (active, past_due, unpaid)` and `now >= current_period_end` → roll the period (`SubscriptionRenewer`):
   - If `cancel_at` ≤ `current_period_end` (or `cancel_at_period_end`): final invoice (metered arrears + pending items,
     no new licensed charge) then `canceled`.
   - Else next period `[old_end, addInterval]`; renewal invoice: licensed items in advance for the new period, metered items
     in arrears for the old period, pending items (proration, add_invoice_items once), discounts, tax, customer balance
     applied. Zero total → paid immediately. Emit `customer.subscription.updated` (previous_attributes with the
     old period) before `invoice.created`.
   - Apply `pause_collection` behavior (5.6) or collection method (`send_invoice`: due_date = finalize + days_until_due).
5. `cancel_at <= now` → cancel (final invoice as in 4).
6. Past-due/dunning transitions are M9.

## 7. Cancel, list, retrieve

- `DELETE /v1/subscriptions/{id}` params `invoice_now` (default false), `prorate` (default false), `cancellation_details`.
  Status → `canceled`, `canceled_at=now`, `ended_at=now`, `cancel_at_period_end` unchanged, reason
  `cancellation_requested`. `prorate=true` adds credit lines for unused licensed time; `invoice_now=true` creates and
  finalizes a final invoice with unbilled metered usage + pending items (+ credits); negative → customer balance.
  Without `invoice_now`, pending prorations are discarded unless `prorate=true`: then they (with the credit) stay as
  customer pending items for the customer's next invoice. Other pending items (merchant-created, `add_invoice_items`)
  always stay for the customer's next invoice. Draft renewal
  invoices of this sub are deleted; open invoices stay open (merchant can void). If a schedule manages it, the schedule
  is canceled too (status `canceled`, event `subscription_schedule.canceled`).
- `GET /v1/subscriptions/{id}`, `GET /v1/subscriptions` filters: `customer`, `price`, `status` (any status or `all`;
  `ended` = canceled + incomplete_expired; default excludes `canceled` and `incomplete_expired`), `collection_method`,
  `created[gt|gte|lt|lte]`, `current_period_end[…]`, `current_period_start[…]`, `test_clock`. Expand: `customer`,
  `latest_invoice`, `schedule`, `discounts`, `default_payment_method`, `items.data.price.product`.
- `POST /v1/subscriptions/{id}/resume` (status `paused` only; also run by the engine at `pause_resumes_at`): params
  `billing_cycle_anchor` now|unchanged (default `now`), `proration_behavior`. `now`: anchor and period start at the
  resume moment, period end = resume + interval, invoice created and requested at once (price − pause credit + usage up
  to the pause). `unchanged`: period = resume → next anchor boundary, prorated stub charged from the resume (or from the
  old period end when the pause gave no credit). Frozen invoices are thawed with their timeline shifted; status
  `trialing` if the trial was paused midway (trial_end = resume + remaining trial), `past_due`/`unpaid` if an invoice is
  already overdue, else `active`; emits `customer.subscription.updated` + `customer.subscription.resumed`.

Events (type → data.object is the subscription; `previous_attributes` carries old values of changed top-level keys, and
for hashes only the changed sub-keys, for arrays like `items` the whole old array):
`customer.subscription.created` · `.updated` (every persisted change: status, items, period roll, flags, metadata) ·
`.deleted` (on reaching `canceled`; not for `incomplete_expired`) · `.paused` · `.resumed` · `.trial_will_end`.

## 8. Subscription Schedules

### 8.1 Object

`id` `sub_sched_…`, `object: "subscription_schedule"`.

| Field | Type | Notes |
|---|---|---|
| customer | string expandable | immutable |
| subscription | string\|null expandable | set when the schedule is active/completed; null for not_started, released |
| status | `not_started`\|`active`\|`completed`\|`released`\|`canceled` | see 8.4 |
| end_behavior | `release`\|`cancel` | default `release`; `none`/`renew` (newer) are rejected |
| current_phase | `{start_date,end_date}`\|null | only while `active` |
| phases | array | see below, 1..10 |
| default_settings | object | `billing_cycle_anchor: automatic\|phase_start`, `collection_method`, `default_payment_method`, `description`, `invoice_settings{days_until_due}` |
| created, canceled_at, completed_at, released_at | ts | |
| released_subscription | string\|null | |
| metadata, livemode, test_clock | | |
| application, billing_mode, pause_schedules, renewal_interval | | skip |

Phase object: `start_date`, `end_date`, `items[]` (`price`, `quantity`, `metadata`, `tax_rates`, `discounts`),
`add_invoice_items[]`, `billing_cycle_anchor` (`automatic`|`phase_start`, null = inherit default_settings), `collection_method`,
`default_payment_method`, `default_tax_rates`, `description`, `discounts[]` (`coupon`|`promotion_code`|`discount`),
`invoice_settings{days_until_due}`, `metadata`, `proration_behavior` (`create_prorations` default | `none` |
`always_invoice`), `trial_end`, `currency` (derived), `iterations` (input; also exposed back as written), `duration`
(input `{interval: week|month|year, interval_count}`). Skip `billing_thresholds`, `on_behalf_of`, `transfer_data`,
`application_fee_percent`, `trial_continuation`, `trial_offer`.

Inheritance: phase value overrides schedule `default_settings`, which overrides customer/account defaults. Phase attributes
set on the subscription when the phase starts persist after the phase ends unless the next phase changes them.
Phase `metadata` merges into the subscription on entry: non-empty values add/overwrite, empty values unset keys. Updating
subscription metadata directly does not change phase metadata.

### 8.2 Create — `POST /v1/subscription_schedules`

Params: `customer`, `start_date` (`now`|ts, default `now`; past ts = backdate), `end_behavior`, `phases[]`,
`default_settings`, `metadata`, `from_subscription` (exclusive with every other param except `expand`).

- `from_subscription`: sub must be `active`/`trialing` and without a schedule (400 otherwise). Schedule becomes `active`
  at once with a single phase mirroring the sub: items/quantities, `start_date=current_period_start`,
  `end_date=current_period_end` (plus the sub's discounts, collection settings, trial), `end_behavior=release`. The sub gets
  `schedule` set. No invoice or status change. The usual flow afterwards is `POST /{id}` with `phases` (keeping the current
  phase and appending new ones).
- Phase boundaries: exactly one of `end_date`, `iterations`, `duration` per phase. `end_date` of phase N equals
  `start_date` of phase N+1; later phases may omit `start_date`. `iterations` multiplies the phase's billing interval
  (`iterations=2` on a 3-month price → 6 months). `duration` = `{interval, interval_count}` explicit. All computed phase
  dates are stored as `start_date`/`end_date` timestamps, using BillingCycle month arithmetic (clamping) from the phase
  start. **[decision]** a phase `trial_end` does not extend the phase; it must be ≤ `end_date`. Phase length counts from
  `start_date`, so the trial is inside the first iteration.
- Every phase must have ≥1 item, recurring prices only, same currency across phases, same interval within a phase.
- `start_date` future → status `not_started`, no subscription. `start_date` now/past → status `active` and the
  subscription is created in the same request (below).
- Max one non-ended schedule per subscription; max 10 phases; customer limit of 500 non-ended subs counts scheduled ones.

Schedule-to-subscription creation: build a normal subscription from phase 1 (items, trial from `trial_end`, discounts,
metadata, collection settings, anchor `automatic`: now/phase start unless `phase_start` explicitly requested which is
identical for phase 1). Payment behavior is `allow_incomplete`. **[decision]** The subscription is created `active`
(or `trialing`) even if the first invoice is unpaid, because a schedule cannot carry `payment_behavior`; renewal grace
and dunning rules apply. Sub `schedule` = this id. Events: `subscription_schedule.created`, `customer.subscription.created`,
invoice events, then `subscription_schedule.updated` is **not** emitted for the activation (it is part of created).
For a future start, the engine performs the same activation at `start_date`, emitting `subscription_schedule.updated`
(status `not_started` → `active`) and `customer.subscription.created`.

### 8.3 Update — `POST /v1/subscription_schedules/{id}`

Params: `phases[]`, `end_behavior`, `default_settings`, `metadata`, `proration_behavior` (default `create_prorations`),
`expand`. Only `not_started` and `active` schedules can be updated (400 `schedule_not_updatable` otherwise).

- `phases` **replaces** the full list of present and future phases; past phases may be omitted (they are retained).
  If the current phase is omitted → 400. The current phase must keep its `start_date` (omit or equal; changing it → 400).
  Its `end_date`/`iterations`/`duration` can change; future phases are freely replaceable. Re-validate contiguity.
- When the update changes the billing configuration of the current phase (items, quantities, discounts, tax rates,
  collection settings), apply it to the live subscription right now exactly like an update to the subscription, with
  the top-level `proration_behavior` and 5.2 rules. Metadata/description-only changes never prorate.
- A phase's own `proration_behavior` is stored and used at its future transition; changing it only affects phases that
  have not started.
- `not_started`: everything editable including `start_date` (via first phase `start_date`).
- Emit `subscription_schedule.updated` (+ `customer.subscription.updated` if the sub changed).

### 8.4 Status machine and transitions

```
not_started --(now >= start_date)--> active --(last phase ends)--> completed
     |                                  |
     +--cancel--> canceled              +--release--> released
                                        +--cancel---> canceled
```
`completed`, `released`, `canceled` are terminal.

Phase transition (engine, at `now >= phase.end_date`, schedule `active`, next phase exists) — runs inside the sub row lock:
1. Treat it as a subscription update at `t = phase.end_date` (use that as `proration_date` and creation time of lines)
   with `proration_behavior = nextPhase.proration_behavior`.
2. Items: match by price. Same price → keep `si_`, update quantity/tax_rates/discounts. Missing in the next phase →
   delete. New price → add. Different interval or currency (currency change → reject at validation) → anchor reset to
   phase start, immediate invoice.
3. Anchor: `automatic` (default) keeps the anchor and the current period continues; the new items start mid-period with
   proration lines per behavior. Typical schedules built with `iterations`/`duration` align with period ends so no
   proration arises. `phase_start` resets the anchor to the phase start: new period `[start, start+interval]`, invoice now,
   credit for unused old time per behavior.
4. Apply collection method, `days_until_due`, `default_payment_method`, `default_tax_rates`, `description`, discounts
   (replace set with the phase's), metadata merge, add_invoice_items (as pending items for the first invoice of the phase).
5. Trial: if `nextPhase.trial_end > t`, sub becomes `trialing` until then (credit/anchor like 5.4); if the earlier phase
   was trialing and the next has none, the trial ends now.
6. Set `current_phase`; emit `customer.subscription.updated` (+ invoice events), `subscription_schedule.updated`.
   Multiple elapsed phases (engine was down) are applied sequentially with each `t = end_date`, not skipped.

Final phase end (`now >= last.end_date`):
- On entering the last phase, if `end_behavior=cancel`, set the sub `cancel_at = last.end_date` (does not clear
  other settings; direct editing of `cancel_at` stays blocked).
- `release`: detach the sub (`sub.schedule=null`, schedule `subscription` stays set), sub continues untouched with the last
  phase's config; schedule `completed`, `completed_at=now`; events `subscription_schedule.completed`.
- `cancel`: the sub is canceled at `end_date` (normal `cancel_at` handling, final invoice, `customer.subscription.deleted`),
  schedule `completed`, event `subscription_schedule.completed`.

Release — `POST /{id}/release` `{preserve_cancel_date?: bool}`: allowed from `active` only (not_started → 400, use
cancel). Subscription keeps its current state (current phase config), `schedule=null`; schedule `released`,
`released_at`, `released_subscription=sub id`, `subscription=null`; future phases dropped. `cancel_at` set by an
`end_behavior=cancel` last phase is cleared unless `preserve_cancel_date=true`. Events: `subscription_schedule.released`,
`customer.subscription.updated`.

Cancel — `POST /{id}/cancel` `{invoice_now?: bool=true, prorate?: bool=true}`: from `not_started` or `active`. If a sub
exists it is canceled as in section 7 (`invoice_now`, `prorate` forwarded); schedule `canceled`, `canceled_at`. Events:
`subscription_schedule.canceled`, `customer.subscription.deleted`.

`GET /v1/subscription_schedules` filters: `customer`, `scheduled` (bool: `not_started`+`active`), `created`, `canceled_at`,
`completed_at`, `released_at`.

Events: `subscription_schedule.created/updated/released/canceled/completed` (PLAN) plus optional P2
`subscription_schedule.expiring` (7 days before the last phase end when `end_behavior=release`) and
`subscription_schedule.aborted` (when the managed sub is canceled by dunning).

### 8.5 Subscription updates while a schedule manages it

Allowed: `metadata`, `description`, `default_payment_method`, `pause_collection`, `cancellation_details`, DELETE (cancels schedule too).
Rejected with 400 `subscription_managed_by_schedule` (param named): `items`, `trial_end`, `trial_period_days`, `trial_from_plan`,
`billing_cycle_anchor`, `cancel_at`, `cancel_at_period_end`, `discounts`, `add_invoice_items`, `collection_method`,
`days_until_due`, `default_tax_rates`. To change those: update the schedule, or release it first.
A canceled sub (dunning, DELETE) moves its schedule to `canceled`.

## 9. Gotchas and edge cases

- Idempotency on POST create (global middleware); schedule activation by the engine must also be idempotent (lock row,
  re-check status).
- `canceled_at` with `cancel_at_period_end` reflects the update request time, not the end of the period.
- Trial end and period rolls on the same minute: process trial end first (no double invoice).
- Month arithmetic always from the anchor; yearly Feb 29 anchors clamp to Feb 28 in non-leap years.
- Past-due subscription plan change: allowed; prorations use the current paid-assumed state; document the
  `proration_behavior=none` advice.
- Quantity-0 items and $0 total invoices are paid at once and emit `invoice.paid` without a `payment_requested`.
- `always_invoice` with no billable change creates no invoice.
- Customer deletion with live subscriptions cancels them (M1 calls `SubscriptionCanceler`), including schedules.
- Test mode is isolated: a test-mode sub cannot reference live prices/customers (404, not 403).
- Test clock customers: every `now` comes from `Billing::now()`; engine advance of a clock must process all phase/period
  boundaries between old and new time in chronological order.
- Event emission inside the DB transaction commit hook so a rolled back update never emits.
- Expand depth limit 4; `items.data.price.product` expandable.
- Reading `status=past_due` after renewal grace: the sub was `active` until the grace window ended; do not set `past_due`
  at period roll.
- Customer limit counts every non-ended subscription and every not_started/active schedule's subscription.

## 10. Our adaptation (maps onto PLAN.md)

- **No money movement.** No PaymentIntent/SetupIntent, `pending_update`, `payment_settings`, `error_if_incomplete`,
  `pending_if_incomplete`, 3DS handling, Connect fields. Payment outcome arrives via `POST /v1/invoices/{id}/pay` and
  `/payment_failed` (merchant-reported, M9) or provider callbacks (M10).
- **Activation (PLAN 2.4)**: `default_incomplete` default creates `incomplete` until the first invoice is paid, with 23h
  expiry; `allow_incomplete` is active immediately. `send_invoice` is always active. Zero-total first invoices activate at once.
- **Renewal (PLAN 2.5)**: at period end the sub stays `active` during `renewal_grace_hours`; `past_due` only after the
  grace window; `payment_requested` webhooks are re-sent every `payment_request_interval_hours`. Subscriptions services
  call `RenewalEngine`/`DunningEngine` (M9) rather than implementing retries.
- **Tenancy**: Subscription, SubscriptionItem and SubscriptionSchedule use `BelongsToAccount`; all cross-references
  (customer, price, coupon, promotion code, tax rate, schedule) are resolved through scoped queries so wrong account or
  mode is 404 `resource_missing`. Child tables (items, phases) carry `account_id` + `livemode` as well.
- **Services**: `SubscriptionCreator`, `SubscriptionUpdater`, `SubscriptionCanceler`, `SubscriptionRenewer`,
  `TrialEnder`, `ProrationCalculator`, `BillingCycle`, `SubscriptionStateMachine`, `ScheduleManager` (create/update/release/cancel),
  `SchedulePhaseAdvancer`. Every one records events through `EventRecorder`.
- **Tables** (suggested): `subscriptions`, `subscription_items`, `subscription_schedules`, `subscription_schedule_phases`
  (JSON columns for phase items/add_invoice_items/discounts/metadata/settings), pending items live in the invoice item table of M4
  (`proration`, `subscription_id`, `subscription_item_id`, `period_start/end`).
- **Permissions**: restricted keys with resource names `subscriptions`, `subscription_items`, `subscription_schedules`.
- **Dashboard (M14) actions** map to API calls: cancel (now / period end), pause collection, resume, change items, apply
  coupon, end trial, create schedule from subscription.
- **Out of scope for v1**: flexible billing mode, prebilling (`billing_schedules`), pending updates, billing thresholds,
  trial offers, item-level trials, subscription search endpoint, `pause_schedules`, Connect fields, automatic tax.
- **Open decisions flagged above** (all choose behavior most compatible with a merchant-reported payment world):
  schedule-created subs use `allow_incomplete`; `unpaid` keeps creating non-collected invoices; `missing_payment_method`
  uses opaque payment method references; `cancel_at` mid-period moves the anchor and credits the unused tail; update-time
  `default_incomplete` only suppresses automatic payment requests.
