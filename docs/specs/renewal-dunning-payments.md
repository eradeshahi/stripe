# Spec: Renewal, Dunning, Payment States (M9 + M10 core + M4/M6 interplay)

Source: docs.stripe.com (fetched live on 2026-10-30; API version seen: 2026-10-28.endive). Pages used: subscriptions overview,
billing-cycle, collection-method, smart-retries (+pause-on-payment-failure), free-trials, subscription webhooks, invoice /
subscription / PaymentIntent / InvoicePayment objects, event types, invoice pay + mark_uncollectible.
Anything not confirmed on those pages is tagged `(unverified)`. "Keep" = we implement it; "Skip" = deliberately out.

---

## 1. Stripe model in one page

- A **Subscription** owns a billing cycle (`billing_cycle_anchor` + price interval). Each cycle produces an **Invoice**
  (`billing_reason=subscription_cycle`). Stripe finalizes it ~1h after `invoice.created` is acknowledged by webhooks (up to 72h
  if the endpoint keeps failing), then charges `default_payment_method`.
- Payment is tracked by a **PaymentIntent** (+ **InvoicePayment** join object). Invoice status follows payment; the
  subscription status follows the invoice(s) selected by *subscription status resolution* (latest non-void invoice, or all).
- Failures: `invoice.payment_failed` -> sub `past_due` -> Smart Retries / custom schedule -> final action
  (`canceled` | `unpaid` | leave `past_due` | `paused`) -> optionally invoice `uncollectible`.
- First invoice is special: sub is `incomplete` for 23h; failure does not make it `past_due`; expiry -> `incomplete_expired`.

---

## 2. Objects and fields

### 2.1 Subscription (keep unless marked skip)

| Field | Type | Notes |
|---|---|---|
| id `sub_` / object / livemode / created / metadata | std | |
| customer | string | |
| status | enum | `incomplete incomplete_expired trialing active past_due canceled unpaid paused` |
| status_details | object? | `{paused:{type:"subscription",transitioned_at, subscription:{type}}}`; `paused.subscription.type` in `first_payment_failure final_payment_failure pause_requested system trial_end_without_payment_method`. Keep object, only `pause_requested` used in v1 (see 6.3) |
| collection_method | enum | `charge_automatically` (default) `send_invoice` |
| days_until_due | int? | only for `send_invoice`; null otherwise |
| billing_cycle_anchor | ts | UTC reference for all future periods |
| billing_cycle_anchor_config | obj? | `{day_of_month, month?, hour?, minute?, second?}` (P1; month/year intervals only) |
| start_date | ts | may differ from `created` (backdating: skip in v1) |
| trial_start / trial_end | ts? | |
| trial_settings.end_behavior.missing_payment_method | enum | Stripe: `cancel pause create_invoice`. Ours: accept only `create_invoice` (no payment methods exist here) |
| cancel_at_period_end | bool | |
| cancel_at | ts? | future auto-cancel time; resets anchor if before next renewal (skip anchor reset in v1) |
| canceled_at | ts? | time of the cancel *request* (not period end) |
| ended_at | ts? | actual end |
| cancellation_details | obj? | `{reason: cancellation_requested\|payment_disputed\|payment_failed, comment, feedback}`; we only emit `cancellation_requested` and `payment_failed` |
| latest_invoice | string? | most recent invoice created (any status) |
| pause_collection | obj? | `{behavior: keep_as_draft\|mark_uncollectible\|void, resumes_at}`; status stays unchanged; invoices keep being created |
| items.data[] | list | `si_`; each exposes `current_period_start`, `current_period_end` (Stripe moved these off the sub object). We store the cycle once on the subscription and mirror it onto every item (all items share one interval) |
| default_payment_method / default_source / payment_settings / pending_update / pending_setup_intent / transfer_data / on_behalf_of / application_fee_percent / billing_thresholds | | Skip |
| billing_mode | obj | `{type: classic\|flexible}`; Skip, behave as `classic` |
| test_clock | string? | M12 |

Our additions on Subscription: `past_due_since` (ts?), `unpaid_since` (ts?) - internal, hidden from API or under `status_details`.

### 2.2 Invoice (collection-related subset)

| Field | Type | Notes |
|---|---|---|
| status | enum | `draft open paid uncollectible void` |
| billing_reason | enum | keep `manual subscription_create subscription_cycle subscription_update upcoming automatic_pending_invoice_item_invoice`; skip `subscription_threshold quote_accept subscription` |
| collection_method | enum | copied from subscription at creation; change on sub affects only later invoices |
| auto_advance | bool | `true` = engine may finalize/request/retry. Forced `false` for `paid void uncollectible`, and for invoices of `canceled`/`unpaid` subs |
| attempted | bool | a payment attempt (success or reported failure) has been recorded |
| attempt_count | int | number of failed/successful attempts recorded; manual re-reports after the first do NOT advance the retry schedule (Stripe rule) |
| next_payment_attempt | ts? | Stripe: null for `send_invoice`. Ours: time of the next `invoice.payment_requested`, null when none scheduled |
| amount_due / amount_paid / amount_remaining / amount_overpaid | int | `amount_remaining = amount_due - amount_paid`; overpay -> credited to customer balance, event `invoice.overpaid` |
| amount_paid_off_stripe | int (includable) | Stripe: paid outside Stripe. Ours: sum paid via merchant report/manual (i.e. all of them) - expose as `amount_paid_out_of_band` |
| due_date | ts? | only `send_invoice` (finalized_at + days_until_due) |
| period_start / period_end | ts | invoice-level window; lines carry their own `period` |
| status_transitions | obj | `finalized_at paid_at voided_at marked_uncollectible_at` |
| status_details | obj? | uncollectible reason: `max_payment_attempts` (dunning exhausted), `payment_not_received` (send_invoice not paid), `user_forgiven` (manual). Void reason: free text/`incomplete_expired` (ours) |
| webhooks_delivered_at | ts? | Skip (see 8.1: we do NOT gate collection on webhook acks) |
| automatically_finalizes_at | ts? | keep: finalize time while `draft` with auto_advance |
| last_finalization_error | obj? | keep (`{code, message}`); event `invoice.finalization_failed` |
| payments | list (expand) | InvoicePayment rows, see 2.3 |
| parent.subscription_details.subscription | string | link to sub (Stripe basil shape) |
| number, hosted_invoice_url, invoice_pdf, lines, totals, discounts, tax | | owned by M4 |

### 2.3 Payment (our M10 object, merges PaymentIntent + InvoicePayment)

Stripe splits `payment_intent` (money attempt) and `invoice_payment` (invoice <-> payment link; `status open|paid|canceled`,
`amount_requested`, `amount_paid`, `payment.type = payment_intent|charge|out_of_band_payment`). One payment can pay several
invoices there. We do 1 payment : 1 invoice, so a single object `pay_...`:

| Field | Type | Notes |
|---|---|---|
| id / object=`payment` / livemode / created / metadata | std | |
| customer, invoice | string | invoice required in v1 |
| amount, amount_received, currency | int,int,str | `amount_received` = amount once `succeeded`, else 0 |
| status | enum | `requires_payment_method requires_action processing succeeded canceled failed` (see 4.3) |
| provider | enum | `merchant` (reported via API), `gateway`, `fake` |
| reference | string? | merchant `payment_reference` or provider txn id; unique per (account, livemode, provider) |
| last_payment_error | obj? | `{code, decline_code, message, type}`; keep `code`, `decline_code`, `message` |
| paid_out_of_band | bool | true for `provider=merchant` (Stripe's `paid_out_of_band` analog) |
| canceled_at, cancellation_reason | | reasons we use: `void_invoice failed_invoice abandoned automatic` (subset of Stripe's `abandoned automatic duplicate expired failed_invoice fraudulent requested_by_customer void_invoice`) |
| paid_at | ts? | merchant-supplied `paid_at` allowed, must be <= now and >= invoice.finalized_at - 1 day |

---

## 3. Endpoints and parameters

Stripe (for reference, keep): `POST /v1/invoices/{id}/pay`, `/finalize`, `/void`, `/mark_uncollectible`, `/send`;
`POST /v1/subscriptions/{id}` (update), `DELETE /v1/subscriptions/{id}` (cancel), `POST .../resume`, `.../pause` (skip).

Stripe `POST /v1/invoices/{id}/pay` params: `paid_out_of_band` (bool, default false), `forgive`, `mandate`, `off_session`
(default true), `payment_method`, `source`. With `paid_out_of_band=true` no charge is made and the invoice becomes `paid`.
Returns the invoice. Our `pay` is always out-of-band.

Ours (PLAN 2.3, authoritative; refinements marked):

| Endpoint | Params | Behaviour |
|---|---|---|
| `POST /v1/invoices/{id}/pay` | `payment_reference` (req, <=255), `amount?` (int, default `amount_remaining`), `paid_at?` (ts), `metadata?` | Creates Payment(`succeeded`, provider=merchant). Sum >= amount_due -> invoice `paid`. Partial -> invoice stays `open`, `amount_remaining` shrinks (refinement). Same `payment_reference` again -> 200 with the same invoice (idempotent). Different reference on an already-paid invoice -> 400 `invoice_already_paid`. Void -> 400 `invoice_not_payable`. Draft -> 400 `invoice_not_open`. `uncollectible` -> allowed (becomes `paid`) |
| `POST /v1/invoices/{id}/payment_failed` | `failure_code?`, `failure_message?`, `decline_code?` | Creates Payment(`failed`), `attempt_count++` (first report only advances schedule rules, see 5.4). Only valid on `open` invoices (else 400 `invoice_not_open`). Emits `invoice.payment_failed` + `payment.failed` |
| `POST /v1/invoices/{id}/request_payment` (ours) | none | Manual re-trigger of `invoice.payment_requested` now (resets nothing in the schedule). Analog of paying "out of schedule". 400 if not `open` or `collection_method!=charge_automatically` |
| `POST /v1/invoices/{id}/mark_uncollectible` | none | `open` -> `uncollectible`, reason `user_forgiven`. Stops requests |
| `POST /v1/invoices/{id}/void` | none | `open`/`draft`(finalized never) -> `void`; cancels open Payments |
| `GET/POST /v1/billing_settings` | see 7 | per account+livemode |

All write endpoints take `Idempotency-Key`. Auth scopes: `invoices:write`. A restricted key cannot call `pay` unless it has
`invoices:write` explicitly.

Validation order for `pay` / `payment_failed`: tenant scope (404 if foreign), status, idempotency/reference, amount > 0 and
<= amount_remaining (+ overpay allowed only when `amount` is given explicitly, 400 `amount_too_large` otherwise).

---

## 4. State machines (exact rules)

### 4.1 Invoice

```
draft --finalize--> open --pay(full)--> paid
  |                  |  \--mark_uncollectible--> uncollectible --pay--> paid
  |                  |  \--void--> void           uncollectible --void--> void
  \--delete (never finalized only)                 paid/void are terminal
```
- Zero `amount_due` (trial, 100% discount, balance covers it) -> invoice goes `draft -> open -> paid` inside finalization with
  no payment request (Stripe does this at finalize). `invoice.paid` is emitted, `payment_requested` is not.
- `paid` is terminal (Stripe: paid cannot be voided; refund via credit note/refund reference, M5).
- Draft invoices of subscriptions: Stripe waits ~1h before finalizing ("draft period") so items can be added. Ours: setting
  `invoice_draft_minutes` default `0` (finalize in the same tick, matches PLAN 2.5 step 1); a non-zero value is honoured via
  `automatically_finalizes_at`.
- Invoices created while sub is `unpaid`: created `draft`, `auto_advance=false`, never finalized by the engine.

### 4.2 Subscription - transition table

| From | Trigger | To | Events (in order) |
|---|---|---|---|
| (new) | create, trial_end in future | `trialing` | `customer.subscription.created`, `invoice.created/finalized/paid` ($0), `invoice.payment_succeeded` |
| (new) | create, `default_incomplete`, first invoice amount_due > 0 | `incomplete` | `customer.subscription.created`, `invoice.created`, `invoice.finalized`, `invoice.payment_requested` |
| (new) | create, `allow_incomplete`, amount_due > 0 | `active` | same as above (PLAN 2.4; first invoice then follows normal grace/dunning) |
| (new) | create, first invoice amount_due = 0 | `active` | created, invoice created/finalized/paid |
| `incomplete` | first invoice paid | `active` | `invoice.paid`, `customer.subscription.updated` (prev status) |
| `incomplete` | first invoice failure reported | stays `incomplete` | `invoice.payment_failed` only |
| `incomplete` | 23h after creation, invoice unpaid | `incomplete_expired` (terminal) | `invoice.voided`, `customer.subscription.updated` |
| `trialing` | `trial_end` reached | `active` | `customer.subscription.updated`, `invoice.created` (reason `subscription_cycle`), `finalized`, `payment_requested` (or `paid` if 0) |
| `trialing` | update `trial_end=now` | `active` | `customer.subscription.updated`, invoice (reason `subscription_update`), anchor reset to now |
| `active` | period_end reached, renewal invoice open | `active` | `customer.subscription.updated` (period rolled), `invoice.created/finalized/payment_requested` |
| `active` | grace expires, invoice open | `past_due` | `customer.subscription.updated`, `invoice.overdue` |
| `active` | failure reported on latest invoice (refinement) | `past_due` | `invoice.payment_failed`, `customer.subscription.updated` |
| `past_due` | latest invoice paid | `active` | `invoice.paid`, `customer.subscription.updated` |
| `past_due` | dunning exhausted, final_action=`cancel` | `canceled` | `customer.subscription.updated`, `customer.subscription.deleted` |
| `past_due` | dunning exhausted, final_action=`unpaid` | `unpaid` | `customer.subscription.updated` |
| `past_due` | dunning exhausted, final_action=`keep_past_due` | `past_due` | `invoice.marked_uncollectible` only if setting on |
| `unpaid` | latest invoice paid or marked uncollectible(`user_forgiven`) | `active` | `invoice.paid`/`marked_uncollectible`, `customer.subscription.updated` |
| any non-terminal | cancel immediately | `canceled` | `customer.subscription.deleted` (no `updated`) |
| `active`/`past_due` | `cancel_at_period_end` and period_end reached | `canceled` | `customer.subscription.deleted`; NO renewal invoice |

Rules:
- `canceled` and `incomplete_expired` are terminal: only `metadata` is writable. `incomplete`: only `metadata` and
  description-like fields writable; any item/price/quantity/trial change -> 400 `subscription_incomplete`.
- On cancel: all unpaid invoices of the sub get `auto_advance=false` (Stripe), open Payments canceled, no more requests.
  `canceled_at` = request time; `ended_at` = actual end; `cancellation_details.reason` = `cancellation_requested` for user/API
  cancel and `payment_failed` for dunning cancel.
- `past_due` keeps creating invoices each cycle (and requesting payment on them). `unpaid` keeps creating them as drafts.
- Voided invoices never influence status. Resolution policy (setting `status_resolution`): `latest_invoice` (default; Stripe
  default): status derives from the newest non-void invoice; paying it or marking it uncollectible re-activates. `all_invoices`
  (P2): every finalized, due, unpaid invoice from the last 37 months blocks `active`; an `uncollectible` invoice blocks only if
  reason is `max_payment_attempts` or `payment_not_received`.
- send_invoice subs: stay `active` while the invoice is unpaid and before `due_date`; become `past_due` when `due_date` passes
  unpaid; then `canceled`/`unpaid` after the extra deadline (Stripe offers 30/60/90 days; ours `dunning_max_days` after due_date).

### 4.3 Payment status

`requires_payment_method` (created, nothing reported) -> `requires_action` (provider needs customer step, 3DS-like)
-> `processing` (async method pending) -> `succeeded` | `failed` | `canceled`. `succeeded`, `failed`, `canceled` are terminal.
Stripe's PI returns to `requires_payment_method` after a failed attempt and records `last_payment_error`; we instead close the
attempt as `failed` and create a fresh Payment for the next attempt (attempts are an audit trail). `requires_confirmation` and
`requires_capture` are Skip.
Mapping Stripe -> invoice/sub (from the overview page): succeeded -> invoice `paid`, sub `active` (per resolution policy);
card failure (`requires_payment_method`) -> invoice `open`, sub `incomplete` (first invoice) or `past_due` (renewal);
`requires_action` -> invoice `open`, sub `incomplete`/`past_due`, event `invoice.payment_action_required`.
`processing`: sub of delayed methods can go `active` immediately; while any Payment of the invoice is `processing` we suppress
payment requests and past_due escalation for up to `processing_timeout_hours` (default 120, ours), then treat as unreported.

---

## 5. Renewal, retries, dunning

### 5.1 Period rollover (Stripe rules)

- Interval from price (`day|week|month|year` x `interval_count`). Periods are always computed from the **anchor**, never by
  adding to the previous end (prevents drift): `period_n_start = anchor + n*interval`, clamped to the last valid day of the month
  (Jan 31 monthly -> Feb 28/29 -> Mar 31 -> Apr 30). Time-of-day and timezone: UTC, kept from the anchor.
- Default anchor = subscription creation time, or `trial_end` when trialing. Explicit `billing_cycle_anchor` (ts) or
  `billing_cycle_anchor_config` (P1). First period before a future anchor is a prorated stub (M6/M4 own proration).
- `billing_cycle_anchor=now` on update resets anchor and invoices immediately (M6).
- Renewal happens at `current_period_end`: new period `[end, next)`, invoice `billing_reason=subscription_cycle`; licensed items
  in advance for the new period, metered usage for the closed period in arrears, plus pending prorations/items.
- Invoice `created` timestamp = the engine's as-of time (test clock aware), line `period` = service period.
- Catch-up: if the engine was down, roll one period per iteration of the same tick until `period_end > now`, each with its own
  invoice and `created` = that period boundary; cap 12 per sub per tick, remainder next tick.
- `invoice.upcoming` (charge_automatically only; Stripe: not sent for `send_invoice`): emitted `upcoming_invoice_days` before
  renewal (Stripe default 7, configurable); `data.object` is a preview invoice with `id=null`, `billing_reason=upcoming`.
  P2 (needs preview engine from M4).

### 5.2 Trial end

- `trial_end` (ts, <= 730 days ahead) or `trial_period_days`. Creation emits a $0 invoice whose line says "Free trial".
- `customer.subscription.trial_will_end` is emitted 3 days before `trial_end` (immediately if trial is shorter than 3 days).
- At trial end: new period starts at `trial_end`, sub -> `active`, invoice reason `subscription_cycle`, normal collection
  incl. grace window. `trial_end=now` on update ends the trial now (reason `subscription_update`).
- Stripe `missing_payment_method=cancel|pause|create_invoice`: not applicable (no payment methods); behave as `create_invoice`.

### 5.3 Stripe retry mechanics (reference only)

- Smart Retries (ML-timed): window 1w / 2w / 3w / 1m / 2m with a number of attempts; recommended default **8 attempts in 2
  weeks**. Custom schedule: up to **3** retries, each N days after the previous attempt. Retry uses the first available PM:
  subscription default_payment_method -> subscription default_source -> customer invoice_settings.default_payment_method ->
  customer default_source.
- No retry for hard declines (`incorrect_number lost_card pickup_card stolen_card revocation_of_authorization
  revocation_of_all_authorizations authentication_required highest_risk_level transaction_not_allowed`): retries stay
  *scheduled* and `attempt_count` keeps incrementing but charges only execute once a new PM exists.
- `invoice.payment_failed` after every failed attempt; `next_payment_attempt` on the invoice (or in `invoice.updated` when
  Automations are used). After the last retry the account-level action runs: cancel / mark unpaid / leave past_due /
  pause (eligible subs only). Optionally mark invoice uncollectible. Changing settings affects only future retries.
- Pause-on-failure: `paused` + `status_details.paused.subscription.type = first_payment_failure|final_payment_failure`;
  invoice stays `open`; Skip in v1.
- Stripe's closest analog of our request: event `invoice.payment_attempt_required` ("requires a payment using a payment method
  that cannot be processed by Stripe"). We keep our own name `invoice.payment_requested` (PLAN 4) and may alias nothing.

### 5.4 Our schedule (map of PLAN 2.5)

Clock: `T0` = invoice finalization time. `G = renewal_grace_hours` (24), `I = payment_request_interval_hours` (6).

1. `T0`: invoice `open`, emit `invoice.payment_requested` attempt=1 (`phase=grace`). `next_payment_attempt = T0 + I`.
2. Grace phase: while open and `now < T0 + G`: re-emit at `T0 + k*I` (k=1..). With defaults: 0h, 6h, 12h, 18h (4 emissions;
   the emission that would land exactly on `T0+G` is skipped, the escalation below replaces it).
3. `T0 + G` unpaid and no processing Payment -> sub `past_due` (if it was `active`), `past_due_since = T0+G`, emit
   `invoice.overdue` + `customer.subscription.updated`. Invoice stays `open`.
4. Dunning phase (`phase=dunning`): emit `invoice.payment_requested` at `past_due_since + d` for each `d` in
   `dunning_retry_days` (default 1,3,5,7 days). No 6h cadence any more.
5. `past_due_since + dunning_max_days` (14): apply `final_action` (cancel | unpaid | keep_past_due); if
   `mark_uncollectible_on_final` then invoice -> `uncollectible` (reason `max_payment_attempts`). All further requests stop.
6. A reported failure inside the grace window: record it, emit `invoice.payment_failed`, move sub to `past_due` now
   (`past_due_since = now`; refinement vs PLAN 2.5 step 4, consistent with Stripe where the first failure flips `past_due`),
   switch to the dunning schedule relative to `past_due_since`, but keep the remaining 6h grace emissions off. Reported
   failures after the first never reset the clock or add emissions.
7. Any successful report at any time: invoice `paid`, `auto_advance=false`, schedule cleared, sub re-evaluated
   (`past_due`/`unpaid` -> `active` if the resolution policy says nothing else blocks it).
8. First invoice of an `incomplete` sub: same emission cadence for 23h (no `past_due`), then expiry (4.2).
9. Hard-decline hint: payload carries `last_payment_error.decline_code` and `retryable=false` when the last reported code is in
   the Stripe hard-decline list; emissions continue (merchant decides) - mirrors "scheduled but not executed".

`attempt` in the payload = index of this request for this invoice (1-based). `attempt_count` on the invoice = recorded
payment attempts (reported successes/failures), as in Stripe. Do not conflate; both appear in the event.

`invoice.payment_requested` payload (additions beside `data.object=invoice`):
```
data.payment_request = { attempt, phase: "grace"|"dunning"|"incomplete", requested_at, next_request_at|null,
  deadline_at (end of the current phase), retryable: bool, last_payment_error|null, amount_remaining, currency,
  dedupe_key: "<invoice_id>:<attempt>" }
```
Event id is unique per emission; `dedupe_key` is stable across webhook redeliveries of that emission, so the merchant can make
its charge idempotent (and should also pass it as `payment_reference` basis).

---

## 6. Event types emitted by this area

Stripe -> keep: `customer.subscription.created|updated|deleted|trial_will_end|paused|resumed`,
`invoice.created|finalized|finalization_failed|paid|payment_failed|payment_action_required|upcoming|updated(skip)|voided|
marked_uncollectible|overdue|overpaid|will_be_due(send_invoice, P2)|sent(send_invoice)`, `invoice_payment.paid` (skip, folded into
`payment.succeeded`), `payment_intent.*` (replaced by `payment.succeeded|failed|requires_action`).
Skipped Stripe events: `customer.subscription.pending_update_*`, `invoice.payment_succeeded` (we emit only `invoice.paid`;
add alias only if needed), `invoice.payment_attempt_required` (replaced by `payment_requested`), `invoice.deleted` (M4 decides).
Ours: `invoice.payment_requested`.

Contract details:
- Every `*.updated` event carries `data.previous_attributes` containing only the changed keys with old values (this is how
  consumers detect `status` transitions, e.g. `{status:"active"}` on the `past_due` event).
- A single state change emits at most one `customer.subscription.updated`; `deleted` is emitted instead of `updated` for cancel.
- Ordering within one engine step: sub updated -> invoice.created -> invoice.finalized -> payment_requested. Events are
  created inside the same DB transaction as the state change (outbox); delivery is async.
- `customer.subscription.paused|resumed` are for the `paused` *status* (Stripe does NOT emit them for `pause_collection`).
- `invoice.finalization_failed`: invoice stays `draft`, sub stays `active`; retried next tick with backoff (our tax/numbering
  errors); no payment requests until finalized.
- `invoice.overdue`: Stripe sends it X days after due date (Automations). Ours: at grace expiry (charge_automatically) or
  `due_date` (send_invoice).

---

## 7. Billing settings (per account + livemode; defaults in config/billing.php)

| Key | Default | Validation |
|---|---|---|
| renewal_grace_hours | 24 | int 0..168 (0 = escalate immediately) |
| payment_request_interval_hours | 6 | int 1..48, must be <= max(grace,1) |
| dunning_retry_days | [1,3,5,7] | 0..8 ints, strictly ascending, each 1..60 |
| dunning_max_days | 14 | int 1..90, >= last retry day |
| final_action | cancel | `cancel` `unpaid` `keep_past_due` (Stripe also `pause`, Skip) |
| mark_uncollectible_on_final | false | bool |
| incomplete_expiry_hours | 23 | fixed in Stripe; keep configurable 1..72 |
| invoice_draft_minutes | 0 | 0..1440 |
| upcoming_invoice_days | 7 | 1..30 |
| trial_will_end_days | 3 | 1..30 |
| status_resolution | latest_invoice | `latest_invoice` `all_invoices`(P2) |
| processing_timeout_hours | 120 | 1..720 |
Changing settings applies to future schedule steps only; already-scheduled `next_request_at` rows are recomputed lazily on
the next tick from stored `past_due_since`/`T0`, never retroactively causing a past_due or cancel that already "should have
happened" more than one tick ago without a grace restart (cap: settings change never cancels within 1h of the change).

---

## 8. Edge cases and gotchas

1. **Webhook-gated finalization (Stripe)**: Stripe delays finalization up to 72h if `invoice.created` is not acked. We do NOT
   copy this: a broken endpoint must not freeze billing; the engine finalizes on schedule and the repeated requests cover loss.
2. **Idempotent engine**: `billing:advance` runs every minute and may overlap. Use row locks (`FOR UPDATE SKIP LOCKED` / atomic
   `UPDATE ... WHERE next_action_at <= now AND version = :v`) and a unique key `(invoice_id, kind, attempt)` on the request log
   so an emission can never double-fire. All transitions are guarded `UPDATE ... WHERE status = :expected`.
3. **Payment arrives while an escalation tick runs**: both go through the same invoice lock; payment wins, escalation re-checks
   `status=open` after locking.
4. **Report races**: `pay` then `payment_failed` on a paid invoice -> 400 `invoice_not_open`. `payment_failed` then `pay`: allowed
   (failed attempt does not close the invoice).
5. **Late reports on terminal states**: `pay` on `uncollectible` re-activates sub (policy 4.2). `pay` on invoice of a `canceled`
   sub: allowed, invoice `paid`, sub unchanged (terminal), event `invoice.paid` still emitted. On `void` or
   `incomplete_expired` subs: rejected.
6. **Cancel during past_due**: immediate cancel stops requests, sets `auto_advance=false` on all open invoices; they remain
   `open` unless `mark_uncollectible_on_final`/manual void.
7. **cancel_at_period_end + unpaid renewal**: no renewal invoice is created at period end; sub goes `canceled`. The previous
   open invoice follows rule 6.
8. **Overpay/partial**: partial keeps `open` and does NOT reset the dunning clock; overpay credits balance (customer balance
   transaction M1) and emits `invoice.overpaid` after `invoice.paid`.
9. **Currency/amount**: `amount` is in the invoice currency minor units; never accept a currency from the merchant.
10. **Test clocks (M12)**: engine receives `$now`; all timers (grace, request interval, dunning offsets, incomplete expiry,
    trial_will_end) derive from stored timestamps + `$now`, never `time()`. Advancing 30 days processes steps in
    chronological order per sub; frozen clock emits each missed request once (not once per interval skipped) - collapse to the
    latest due emission with `attempt` incremented by the number skipped.
11. **Mid-grace settings or collection_method change**: collection_method switch affects only later invoices (Stripe).
12. **Zero-amount renewal** (full discount / balance): paid at finalize; sub stays `active`; no request, no grace.
13. **Item/price change while `past_due`**: allowed (not `incomplete`); proration invoice creation follows M6; paying it does not
    by itself clear an older unpaid latest-invoice rule - resolution 4.2 uses the newest non-void invoice.
14. **Metered usage + trial/pause**: usage during trial is not billed; during `pause_collection=keep_as_draft` invoices stay
    draft and no requests are emitted (M6 owns the behaviour; M9 must skip drafts-by-pause).
15. **Time source for `paid_at`**: merchant value is stored but ordering/dunning uses server `now`; reject future `paid_at`.
16. **Livemode isolation**: every query in the engine runs per (account_id, livemode); a test-mode sub can never be advanced by,
    or emit events to, live endpoints. Payment reports resolve the invoice under the key's context only.

---

## 9. Our adaptation (summary against docs/PLAN.md 2.3 - 2.5)

| Stripe concept | Ours |
|---|---|
| Stripe charges `default_payment_method` | Never. Emit `invoice.payment_requested`; merchant calls `pay` / `payment_failed` |
| PaymentIntent + InvoicePayment | single `payments` row per attempt, `provider` = merchant/gateway/fake |
| `paid_out_of_band=true` on pay | every merchant report is out-of-band; stored as `paid_out_of_band` |
| Smart Retries / custom schedule (<=3 retries or 8 smart) | grace 24h with 6h repeats, then `dunning_retry_days` offsets from `past_due_since`, max 14 days |
| `past_due` at first failed attempt | at first reported failure OR grace expiry, whichever first (the 24h wait is the user's chosen "no report -> past_due" rule) |
| Final action cancel/unpaid/leave/pause | cancel / unpaid / keep_past_due (+ optional uncollectible) |
| 23h incomplete window, `incomplete_expired`, invoice void | same, driven by merchant report of first payment |
| `invoice.payment_failed` from real declines | only from merchant `payment_failed` reports; grace expiry emits `invoice.overdue` instead, no synthetic failure |
| Webhook-gated finalization | not used |
| Customer-facing hosted pay (send_invoice) | PaymentProvider driver callback marks Payment `succeeded|failed`; same invoice/sub transitions |
| Accounts v2 / Connect / on_behalf_of | not applicable; tenancy is account + livemode on every row and every engine query |

Implementation hand-off (M9/M10 owners):
- Tables: `billing_settings(account_id, livemode, ...)`; `payments`; `invoice_payment_requests(invoice_id, attempt, phase,
  requested_at, event_id, unique(invoice_id, attempt))`; invoice columns `next_request_at`, `past_due_since` (or on sub),
  `dunning_started_at`; subscription columns `past_due_since`, `unpaid_since`.
- Service seam: `PaymentReporter::succeeded($invoice, ...)` / `::failed(...)` used by the two API endpoints, the dashboard
  "mark paid", and provider callbacks; it alone mutates invoice/sub status and records events through `EventRecorder`.
- Engine: `BillingEngine::advance(CarbonImmutable $now)`: (1) roll periods, (2) trial_will_end, (3) finalize drafts,
  (4) grace expiry -> past_due, (5) due payment requests, (6) dunning final actions, (7) incomplete expiry. Each step selects by
  an indexed `next_action_at` and processes per-sub in its own transaction.
- Open decisions flagged for the lead: (a) refinement that a reported failure flips `past_due` immediately vs PLAN 2.5 step 4;
  (b) partial payments allowed in v1 (can be narrowed to exact-amount-only if M4 totals are not ready);
  (c) `status_resolution=all_invoices` deferred to P2.
