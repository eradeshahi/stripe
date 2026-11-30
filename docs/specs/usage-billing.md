# Usage-based billing spec (M8): Billing Meters, Meter Events, Summaries, Metered Prices, Legacy Usage Records

Sources: docs.stripe.com API reference (billing/meter, meter-event, meter-event-summary, meter-event-adjustment,
prices/create) and the usage-based billing guides (recording usage, configure meter, invoice grace period, legacy
recording usage), fetched live. Legacy `usage_record_summaries` details were not reachable (404) and are written from
prior knowledge; they are marked `(knowledge)`.

Conventions below: types are Stripe's; **KEEP** = we implement it, **SKIP** = deliberately omitted.
All objects are scoped by `account_id` + `livemode` (see PLAN 2.1); ids carry the usual prefix.

---

## 1. Billing Meter (`billing.meter`, id prefix `mtr_`)

| Field | Type | Notes | Keep |
|---|---|---|---|
| `id` | string | `mtr_…` | KEEP |
| `object` | "billing.meter" | | KEEP |
| `created` | timestamp | unix seconds | KEEP |
| `updated` | timestamp | bumped on update/deactivate/reactivate | KEEP |
| `display_name` | string (<=250) | only mutable field. Not shown to customers | KEEP |
| `event_name` | string (<=100) | immutable. Matches `event_name` on meter events | KEEP |
| `default_aggregation.formula` | enum `sum`/`count`/`last` | immutable | KEEP |
| `customer_mapping.type` | enum `by_id` (only value) | | KEEP |
| `customer_mapping.event_payload_key` | string (<=100) | default `stripe_customer_id` (kept for SDK compatibility) | KEEP |
| `value_settings.event_payload_key` | string (<=100) | default `value` | KEEP |
| `event_time_window` | enum `day`/`hour`/null | pre-aggregated input mode; immutable | KEEP (P1, see 5.4) |
| `status` | enum `active`/`inactive` | | KEEP |
| `status_transitions.deactivated_at` | timestamp/null | set on deactivate, cleared on reactivate | KEEP |
| `livemode` | bool | | KEEP |

### 1.1 Endpoints
- `POST /v1/billing/meters` create. Required: `display_name`, `event_name`, `default_aggregation[formula]`.
  Optional: `customer_mapping{type,event_payload_key}` (both required if object given), `value_settings{event_payload_key}`,
  `event_time_window`. Defaults when omitted: mapping `{by_id, stripe_customer_id}`, value key `value`.
- `POST /v1/billing/meters/{id}` update. Only `display_name`. Any other param -> 400 `parameter_unknown`.
- `GET /v1/billing/meters/{id}` retrieve.
- `GET /v1/billing/meters` list. Params: `limit`, `starting_after`, `ending_before`, `status` (active|inactive). Newest first.
- `POST /v1/billing/meters/{id}/deactivate` -> `status=inactive`, `status_transitions.deactivated_at=now`.
- `POST /v1/billing/meters/{id}/reactivate` -> `status=active`, `deactivated_at=null`.
- `GET /v1/billing/meters/{id}/event_summaries` see section 3.
- No delete endpoint in Stripe. We do not add one.

### 1.2 Rules
- `event_name` is unique per account+livemode (Stripe: "an event name can only be used with a single meter").
  Duplicate -> 400 `resource_already_exists`, param `event_name`. Uniqueness includes inactive meters (the name stays reserved).
- After creation nothing but `display_name` can change. This keeps historical aggregation reproducible.
- State machine (only two states, both transitions idempotent):
  - `active --deactivate--> inactive`; `inactive --reactivate--> active`.
  - deactivate on inactive meter or reactivate on active meter: return the meter unchanged, 200, no event emitted.
- Inactive meter: new meter events are rejected asynchronously (error code `archived_meter`, see 2.4); the meter cannot be
  attached to a new price (price create with `recurring[meter]` -> 400 `invalid_request_error`, param `recurring[meter]`).
  Existing prices/subscription items that already reference it keep working; their usage simply stops accruing.
- Event types emitted: `billing.meter.created`, `billing.meter.updated`, `billing.meter.deactivated`, `billing.meter.reactivated`
  (data.object = the meter; `updated` also carries `previous_attributes`).

---

## 2. Meter Event (`billing.meter_event`) and Adjustments

### 2.1 Object (returned by create; Stripe has no id and no retrieve/list endpoint for events)
```
{ object:"billing.meter_event", created:int, event_name:string, identifier:string,
  livemode:bool, payload:{<string,string>}, timestamp:int }
```
Payload values are strings on the wire (`"25"`); accept numbers too and store as strings. We additionally persist an
internal row id (not exposed) because we must aggregate, dedupe and audit.

### 2.2 Endpoint `POST /v1/billing/meter_events`
| Param | Type | Rules |
|---|---|---|
| `event_name` | string, required, <=100 | must match an existing meter in this account+mode (see 2.4 for the failure mode) |
| `payload` | map, required | must contain meter's `customer_mapping.event_payload_key` and, for `sum`/`last`, `value_settings.event_payload_key`. `count` ignores the value key |
| `identifier` | string, optional, <=100 | idempotency key for the event; generated (uuid) when absent |
| `timestamp` | int unix seconds, optional | default now; must be within the past 35 calendar days and at most 5 minutes in the future |

Response 200 with the event object. Rate limit: Stripe 1000 calls/s/account in live mode and 1 concurrent call per
customer per meter. Ours: per-key rate limiter from M16; no per-customer concurrency lock (we serialize via DB unique index).

### 2.3 Synchronous vs asynchronous validation (gotcha: important)
Stripe validates only shape synchronously: missing `event_name`/`payload`, bad timestamp window, identifier too long,
and (in practice) a meter-less event_name still returns 200 for the sync call. Everything semantic is processed
asynchronously and failures surface as `v1.billing.meter.error_report_triggered` / `v1.billing.meter.no_meter_found` events
(thin events) rather than as HTTP errors. Our adaptation (see section 7) validates more synchronously but still records
the async error classes.

Synchronous (HTTP 400, `invalid_request_error`):
- `timestamp` older than 35 days or more than 5 minutes ahead -> Stripe's async code names are
  `timestamp_too_far_in_past` / `timestamp_in_future`; we use those as the 400 `code` with `param=timestamp`.
- `identifier` > 100 chars, `event_name` > 100 chars, `payload` not a map.

### 2.4 Asynchronous error codes (`reason.error_types[].code`)
`meter_event_customer_not_found`, `meter_event_no_customer_defined`, `meter_event_dimension_count_too_high`,
`archived_meter`, `timestamp_too_far_in_past`, `timestamp_in_future`, `meter_event_value_not_found`,
`meter_event_invalid_value`, `no_meter` (only for the `no_meter_found` event type).
Error event body: `{developer_message_summary, reason:{error_count, error_types:[{code,error_count,sample_errors:[{error_message,request:{id?,idempotency_key?,identifier?}}]}]}, validation_start, validation_end}`,
`related_object` = the meter (absent for `no_meter`). Stripe batches these per ~10s validation window.

### 2.5 Idempotency (identifier)
- Uniqueness of `identifier` is enforced within a rolling window of "at least 24 hours" (per meter / event_name in practice).
  Purpose: absorb accidental retries, not long-term dedupe. A repeated identifier inside the window is silently
  dropped as a duplicate: the same 200 body comes back and nothing is aggregated twice.
- HTTP-level `Idempotency-Key` also applies (PLAN 2.2), independent from `identifier`.
- Generated identifiers cannot dedupe retries (client does not know them), so clients should always send one.

### 2.6 Values
- `value` accepts decimals (e.g. `"0.5"`) and is carried through to invoice quantities (decimal quantity on lines).
- Negative values are allowed (used to correct earlier over-reporting). If the cycle total is negative, the invoice
  line quantity is reported as 0 (clamp at the aggregated total, not per event).
- Non-numeric value -> async `meter_event_invalid_value`; absent value key -> `meter_event_value_not_found`.
- Store values as decimal(24,8) in DB or decimal strings; never floats.

### 2.7 Dimension cardinality (Stripe, we SKIP enforcement in v1)
Meters may have dimension keys (extra payload keys). Stripe caps 10,000 unique combos/meter/hour and 100/customer/meter total;
excess new combos fail async with `meter_event_dimension_count_too_high`. We do not support dimensions (SKIP); extra payload
keys are stored but ignored for aggregation.

### 2.8 Adjustments: `POST /v1/billing/meter_event_adjustments` (`billing.meter_event_adjustment`)
Params: `event_name` (required), `type` (required, only `cancel`), `cancel[identifier]` (required in practice).
Response: `{object, livemode, status:"pending"|"complete", event_name, type, cancel:{identifier}}` (Stripe returns `pending`
then completes async; there is no id in the public object). Rules:
- Only events received within the last 24 hours can be cancelled (Stripe fails it asynchronously; we return 400 `meter_event_adjustment_expired` synchronously).
- Cancelling usage already included in a finalized invoice does NOT change that invoice. Stripe issues no correction;
  this engine does (see 5.2: `billing:usage:reconcile`).
- Cancel is idempotent; cancelled events are excluded from all aggregations and summaries.
- Alternative correction path: send an event with a negative value (works for `sum`; meaningless for `count`/`last`).
- KEEP (P1): cancel type only, synchronous completion (`status:"complete"`).

---

## 3. Meter Event Summary (`billing.meter_event_summary`)

`GET /v1/billing/meters/{id}/event_summaries`

| Param | Type | Rules |
|---|---|---|
| `customer` | string, required | customer id |
| `start_time` | timestamp, required | inclusive; must be minute-aligned (multiple of 60) |
| `end_time` | timestamp, required | exclusive; minute-aligned; must be > start_time |
| `value_grouping_window` | `hour`/`day`, optional | none -> one summary for the entire range. `hour`: start/end aligned to the hour. `day`: aligned to UTC midnight |
| `limit`, `starting_after`, `ending_before` | standard list params | |

Object: `{id:"mtrusg_…", object:"billing.meter_event_summary", aggregated_value:number, start_time:int, end_time:int, livemode:bool, meter:"mtr_…"}`.
Response is a normal list object with `url:"/v1/billing/meters/:id/event_summaries"`.

Rules and gotchas:
- Aggregation uses the meter's `default_aggregation.formula` over events whose `timestamp` is in `[start_time, end_time)`.
- Stripe's sample shows hour buckets in descending order (latest first). We return every bucket in range, with 0 for empty
  ones, ordered newest first (`start_time` desc); easier to chart.
- "Eventually consistent": aggregation is async at Stripe. Ours is computed on read from the events table (consistent).
- `last` with a window: last event (by `timestamp`, tie -> latest `created`) inside each window. `count`: number of events,
  value ignored. `sum`: sum of values, may be negative in a window (only the invoice clamps at 0).
- Summary ids are synthetic: encode `meter|customer|start|end` (opaque, base64url) with prefix `mtrusg_`.
- Unknown customer or meter belonging to another account/mode -> 404 `resource_missing`.

---

## 4. Metered prices

A price links to a meter via `recurring.meter` (string meter id) together with `recurring.usage_type=metered`.
- `recurring.usage_type`: `licensed` (default) or `metered`. `metered` requires `recurring.meter` in the meter-based model.
- Legacy (non-meter) metered prices carried `recurring.aggregate_usage`: `sum` (default), `last_during_period`,
  `last_ever`, `max`. New API versions removed it for meter-backed prices; aggregation now comes from the meter. SKIP
  `aggregate_usage` except as read-only/derived when serving legacy usage records (section 6). Implemented (2026-12):
  prices without a meter accept and return `recurring.aggregate_usage` (null for meter-backed and licensed prices).
- `billing_scheme`: `per_unit` (price `unit_amount` x usage) or `tiered` (`tiers_mode` graduated|volume, `tiers[]`).
  `transform_quantity{divide_by, round up|down}` is allowed for per_unit and cannot be combined with `tiers`.
  Metered price quantity = aggregated usage after clamp(>=0), then `transform_quantity`, then tier math.
- Stripe rule: a subscription item for a metered price takes **no `quantity`** (sending one -> 400). Usage is the quantity.
- A price whose meter is inactive cannot be created/attached; `recurring.meter` of another account -> 404.
- Meter -> price is one-to-many; price -> meter is exactly one. A meter cannot be changed on an existing price (prices are immutable on amounts; archive and recreate).
- Metered usage is billed **in arrears**: the line for period P is created on the renewal invoice at the end of P.
  Licensed items on the same subscription bill in advance on the same invoice (PLAN 2.5 step 1).
- Invoice line for metered item: `quantity` = billed usage (decimal), `amount` = price math, `period` = the usage period (the one that ended),
  `price`, `subscription_item`, `proration=false`. A `$0` line is still emitted so the usage is visible.
- Metered items are never prorated on mid-cycle quantity changes (no quantity). Changing/removing a metered item mid-cycle
  causes the already accrued usage to be invoiced on the next invoice (Stripe: removing metered item bills usage at that moment
  with `proration_behavior=create_prorations`/`always_invoice`; with `none` the usage is dropped). We follow: on item removal
  or cancel, final usage is billed on the final invoice unless `invoice_now=false`+`prorate=false` semantics say otherwise.

---

## 5. Billing timing, late events and the grace period

### 5.1 Acceptance window vs billing window (gotcha)
Acceptance (35d back, 5 min forward) only decides whether the event is *stored*. It does not guarantee the usage is billed.
Usage must be reported before the invoice for its service period is finalized.

### 5.2 Invoice finalization grace period
- Every subscription-cycle invoice has a default **1 hour** grace between `draft` creation and finalization; usage reported
  during that window and timestamped inside the period is included. Configurable up to 72h; do not set longer than the service period.
- Only subscription-cycle invoices (and schedule phase-transition invoices that change metered items) pick up grace-window usage.
  Threshold/manual/upcoming invoices use only usage that existed at creation time.
- Late event after finalization: accepted and in meter event summaries, never added to the finalized invoice. Stripe drops it.
  This engine differs on purpose: `billing:usage:reconcile` (hourly) recounts every finalized metered line whose meter
  received or cancelled an event after the line was counted (`usage.computed_at`), and records the difference as a
  `billing.usage_correction` (`billing.usage_correction.created` event, `GET /v1/billing/usage_corrections`). With
  `late_usage=invoice_next` (default billing setting) it becomes a pending invoice item for the next invoice, positive
  for late usage and negative for a cancelled event; with `late_usage=record` it is only recorded. Lines are locked
  while recounted and corrected once per change; lines older than the 35-day event window are not looked at.
  (Stripe does not carry forward usage with a timestamp before the next period.) Event timestamped after draft creation but within next period goes to the next invoice.
- Mid-period price change on the item cancels grace-window re-aggregation (usage reported in grace appears nowhere).
- `invoice.created` webhook failures can delay auto-finalization of auto-collection invoices up to 72h.

### 5.3 Preview
`invoices/create_preview` / `upcoming` shows current accrued usage as the metered line `quantity`; slightly stale at Stripe, exact in ours.

### 5.4 Pre-aggregated mode (`event_time_window`)
With `hour` or `day`, only the latest received event per customer per UTC bucket counts (a newer event in the same bucket
overwrites the earlier one; bucket chosen from event `timestamp` in UTC). Default (null) = raw mode: every event counts, same timestamp does not overwrite.
Implementation: on insert compute `bucket_start`; unique key (meter, customer, bucket_start) with upsert; adjustments
cancel by identifier of the surviving event.

### 5.5 Subscription effects
- `trialing`: usage keeps accruing; first metered invoice at end of first paid period. Trial invoice has no metered lines.
- `canceled` subscription or deleted item: events for that customer/meter still stored; they bill nothing (no open period).
- Events resolve to *subscription items* at invoicing time by (customer, meter via price) — an event is not bound to a
  subscription when ingested. If a customer has two subscriptions with items on the same meter, Stripe bills usage to
  each item's period using the same events (double counts); we avoid that: attribute to the earliest-created active item, document it.

---

## 6. Legacy usage records (`usage_record`, still supported, no meter)

`POST /v1/subscription_items/{id}/usage_records`
| Param | Type | Rules |
|---|---|---|
| `quantity` | integer, required | decimal not supported |
| `timestamp` | int unix or `now`, optional | default now. **Must be within the item's current billing period** else 400 |
| `action` | `increment` (default) / `set` | |

Object: `{id:"mbtu_…", object:"usage_record", livemode, quantity, subscription_item, timestamp}`.

Semantics:
- `increment` assumes price `aggregate_usage=sum`, real-time reporting: adds `quantity` at `timestamp`.
- `set` overwrites the usage at `timestamp` (use with `last_during_period` / `last_ever`); an earlier `set` at the
  same second is replaced.
- Aggregation by price `aggregate_usage`: `sum` = sum of all records in period (default); `last_during_period` = value of last
  record inside the period (0 if none); `last_ever` = last record ever, carried across periods; `max` = max single value in period.
- Clock-skew grace: for `sum` only, a few minutes after a period starts, records for the end of the previous period are
  accepted; if the previous invoice is not finalized they join it, otherwise they bill in the current period. Other modes have no grace.
- Rate limit: 100/s per account. Use idempotency keys for dedupe (legacy has no `identifier`).
- No cancel API; correct mistakes with `action=set` (for `last_*`) or, for sums, a compensating record. We accept negative `increment` quantities, clamped at a period total of 0 on the invoice. `(knowledge)`

`GET /v1/subscription_items/{id}/usage_record_summaries` (`usage_record_summary`, id `sis_…`) `(knowledge)`:
`{id, object, invoice:"in_…"|null, livemode, period:{start,end|null}, subscription_item, total_usage:int}`; newest first, standard pagination.
The first row (`invoice=null`) is the open current period; closed periods reference their invoice.

Decision: KEEP `increment`/`set`, `sum` and `last_during_period` and `last_ever`/`max` aggregation, the summaries list.
Implement legacy records as a thin layer: a `legacy_usage_records` table plus `subscription_items.usage_aggregation`, aggregated by
the same `UsageAggregator` entry point. New work should target meters; legacy items take `quantity` from records, meter items from events.
A price may be either meter-backed or legacy-metered, never both.

---

## 7. Our adaptation (maps onto docs/PLAN.md)

Tenancy and mode
- `meters`, `meter_events`, `meter_event_adjustments`, `usage_records` carry `account_id` + `livemode` and `BelongsToAccount`.
  Meter lookup by `event_name` is always `account_id + livemode` scoped; a test key can never write live usage.
- `event_name` unique index: `(account_id, livemode, event_name)`. Event dedupe index: `(account_id, livemode, meter_id, identifier)`.
- Restricted keys: scopes `billing_meters`, `billing_meter_events` (read/write); events API needs the write scope.

No money movement
- Usage only produces invoice lines; nothing here collects money. Billed usage is computed by `UsageAggregator::forItem($item, $periodStart, $periodEnd)`
  and consumed by the renewal engine (M9) when building the renewal invoice at period end, after the grace window below.
- Invoice line math (tiers, transform_quantity, tax, discounts) is reused from M2/M4; M8 only supplies the decimal quantity.

Ingestion decisions (differences from Stripe, all deliberate)
1. Synchronous validation. Because merchants have no thin-event dashboard, we validate in the request and return 400 for:
   unknown `event_name` (400 `resource_missing`, param `event_name`), inactive meter (`archived_meter`),
   missing customer key (`meter_event_no_customer_defined`), customer not found in account+mode (`meter_event_customer_not_found`),
   missing/invalid value (`meter_event_value_not_found`, `meter_event_invalid_value`), timestamp out of window.
   Rejected events are also recorded in `meter_event_errors` and a daily-ish rollup emits `billing.meter.error_report_triggered`
   (our event type name: no `v1.` prefix; payload shaped like Stripe's `reason.error_types`) so dashboard "invalid events" has data.
2. Event timestamps and billing cut-off: `invoice_grace_hours` per account billing setting, default 1, max 72 (matches Stripe).
   Renewal engine creates the invoice as `draft` at `current_period_end`, finalizes after the grace, so the PLAN 2.5 step 1
   "create + finalize" is split for subscriptions that have metered items only; licensed-only subs finalize immediately.
   Usage with `timestamp` in `[period_start, period_end)` and received before finalization is billed; later is stored, never billed.
3. Duplicates return the original event body with 200 (idempotent); a different payload under the same identifier inside the
   window still returns the original (Stripe does not compare payloads).
4. Retention: `identifier` uniqueness is kept 24h in Stripe; we keep it for the full 35-day acceptance window (a cheap superset, avoids
   double counting) but the contract we document is "at least 24 hours".
5. `payload` keys: customer key resolves a customer by id only (`by_id`); `value` stored decimal(24,8) clamped to |1e15|.
6. Aggregation on read, no async pipeline: summaries and the invoice use SQL over `meter_events` with indexes
   `(meter_id, customer_id, timestamp)`; fine for the target scale. Add a nightly rollup table only if needed (P2).
7. Concurrency: create is `INSERT ... ON CONFLICT DO NOTHING` on the dedupe index inside the request, no per-customer lock.

Dashboard (M14)
- Meters page: list, create (immutable fields flagged), deactivate/reactivate, per-meter usage chart from event summaries
  (hour/day), invalid-event list (from `meter_event_errors`), customer drill-down.
- Subscription detail shows current-period accrued usage per metered item (same aggregator as the upcoming invoice).

Events emitted (M8): `billing.meter.created|updated|deactivated|reactivated`, `billing.meter.error_report_triggered`.
No `meter_event.created` event: Stripe emits none per event and we must not flood webhooks with ingestion traffic.

Out of scope in v1: meter event streams (v2 high-throughput API), meter event sessions, dimensions/filters, `cancel` by time range,
credit grants and alerts, usage thresholds (`billing_thresholds`), `aggregate_usage=max` for meter prices.

## 8. Edge-case checklist for tests (keep to a handful, per PLAN 1)
- Same `identifier` twice -> one aggregated event, both 200.
- Timestamp 36 days old and 6 minutes ahead -> 400; 34 days old -> accepted.
- `sum` negative cycle total -> invoice quantity 0; `last` and `count` formulas against fixed fixtures.
- Event after finalization is in summaries but absent from the invoice (use `travelTo`).
- Inactive meter rejects events and cannot back a new price; the same `event_name` in another account or mode is allowed (tenant isolation).
