# Spec: Discounts (M3) - Coupons, Promotion Codes, Discounts, allocation

Source: docs.stripe.com was reachable and fetched (API reference for coupons, promotion codes, discounts, invoice and
line item objects, event types, and the "coupons and promotion codes" billing guide; API version 2026-10-28).
Allocation/rounding details, the consumption rule for `once` coupons on trials, and the exact set of discount events
are NOT fully documented by Stripe; those parts come from memory plus design decisions and are marked **[decision]**.

---

## 1. Concepts

- **Coupon**: backend-controlled definition of a discount (percent or fixed amount, duration, product scope, limits).
  Immutable except `name` and `metadata`.
- **Promotion code**: customer-facing string (`SPRING25`) that wraps one coupon and adds distribution control
  (customer lock, expiry, redemption cap, first-time-only, minimum amount). Many codes can point at one coupon.
  Codes inherit the coupon's `applies_to`.
- **Discount**: the *application* of a coupon (optionally via a promotion code) to a target. Targets: customer,
  subscription, subscription item, invoice, invoice item. Holds `start`/`end`. Not fetchable by id; appears as ids in
  `discounts` arrays and expands with `expand[]=discounts`.
- "Redeeming" = creating a Discount from a coupon/code. Both applying a coupon directly and entering a promo code count
  against the coupon's `max_redemptions`.

## 2. Objects

### 2.1 Coupon (`object: "coupon"`)

| Field | Type | Keep | Notes |
|---|---|---|---|
| id | string | yes | caller-supplied or generated (8 chars `[A-Za-z0-9]`, e.g. `jMT0WJUD`). No prefix. Unique per account+livemode |
| object | "coupon" | yes | |
| amount_off | int, null | yes | minor units, >0. Exactly one of amount_off / percent_off |
| percent_off | number, null | yes | >0 and <=100, max 2 decimals |
| currency | string, null | yes | lowercase ISO; required with amount_off, null otherwise |
| currency_options | map, null | **skip v1** | multi-currency amounts; do not implement |
| duration | enum | yes | `once` (default) / `repeating` / `forever` |
| duration_in_months | int, null | yes | required and >0 iff duration=repeating; sending it otherwise is a 400 |
| max_redemptions | int, null | yes | >0; total across all customers |
| redeem_by | timestamp, null | yes | last moment of redemption; must be in the future and <= now + 5 years |
| times_redeemed | int | yes | number of Discounts ever created from it |
| valid | bool | yes | computed, see 4.1 |
| name | string, null | yes | max 40 chars; shown on invoices/receipts; falls back to id when null |
| applies_to | {products: [prod ids]} , null | yes | **only returned with `expand[]=applies_to`**; max 500 products; null = everything |
| metadata | map | yes | standard limits |
| created | timestamp | yes | |
| livemode | bool | yes | |
| (deleted stub) | `{id, object:"coupon", deleted:true}` | yes | returned by DELETE |

### 2.2 Promotion code (`object: "promotion_code"`, id prefix `promo_`)

| Field | Type | Keep | Notes |
|---|---|---|---|
| id | string | yes | `promo_` + random |
| active | bool | yes | computed, see 4.2 |
| code | string | yes | `[A-Za-z0-9-]`, max 500; generated (8 chars uppercase alnum, no 0/O/1/I) when omitted. Stored as given, matched case-insensitively |
| promotion | {type:"coupon", coupon:"<id>"} | yes | current Stripe shape. **[decision]** also emit legacy `coupon` as the full coupon object, and accept legacy `coupon=<id>` as input |
| customer | string, null (expandable) | yes | restricts redemption to this customer |
| customer_account / customer_account | - | skip | Accounts v2, ignore |
| expires_at | timestamp, null | yes | defaults to the coupon's `redeem_by` when omitted; cannot exceed it |
| max_redemptions | int, null | yes | cannot exceed the coupon's `max_redemptions` |
| restrictions.first_time_transaction | bool | yes | default false |
| restrictions.minimum_amount | int, null | yes | minor units |
| restrictions.minimum_amount_currency | string, null | yes | required with minimum_amount; must equal the redeeming invoice currency |
| restrictions.currency_options | map | skip v1 | |
| times_redeemed | int | yes | |
| metadata, created, livemode | | yes | |

### 2.3 Discount (`object: "discount"`, id prefix `di_`)

| Field | Type | Keep | Notes |
|---|---|---|---|
| id | string | yes | `di_` + random |
| source | {type:"coupon", coupon:"<id>"} | yes | **[decision]** also emit legacy `coupon` = full coupon object (merchants and dashboard want name/percent without a second call) |
| promotion_code | string, null (expandable) | yes | set when created via a code |
| customer | string, null (expandable) | yes | set for customer-level; **[decision]** also set for sub/item discounts (denormalised owner customer) |
| subscription | string, null | yes | subscription-level |
| subscription_item | string, null | yes | item-level (`si_...`) |
| invoice | string, null | yes | invoice-level |
| invoice_item | string, null | yes | invoice item level; Stripe also uses it for invoice *line item* ids of type=subscription |
| checkout_session | string, null | keep field, always null until M13 | |
| start | timestamp | yes | when applied (backdating: the backdated start of the subscription) |
| end | timestamp, null | yes | start + duration_in_months (calendar months) for `repeating`; null for once/forever |

Exactly one of customer-level / subscription / subscription_item / invoice / invoice_item "target" is set (customer
column additionally filled as owner, see above). Customer-level means `customer` set and the other four null.

### 2.4 Fields added to other objects (owned by M1/M4/M6, defined here)

- Customer: `discount` (legacy single object or null; it is the customer-level Discount) and `coupon` / `promotion_code`
  create/update params that create it. At most ONE customer-level discount; setting another replaces it.
- Subscription: `discounts: [di_...]` (expandable), params `discounts[]` and legacy `coupon`/`promotion_code`.
  Subscription item: `discounts: [di_...]` (item-level).
- Invoice: `discounts: [di_...]`, `total_discount_amounts: [{amount, discount}]` (`discount` expandable),
  `subtotal`, `total`, `total_excluding_tax`.
- Invoice line: `discountable` (bool, always false for prorations), `discounts: [di_...]` (line-level),
  `discount_amounts: [{amount, discount}]`, `amount` (pre-discount; Stripe's `amount` is pre-discount, discount shown
  separately).
- Invoice item (one-off): `discountable` (default true), `discounts[]`.

## 3. Endpoints

All under `/v1`, scopes `coupons` and `promotion_codes` (read/write) for restricted keys. All POSTs accept
`Idempotency-Key`. Standard error shape.

### Coupons
- `POST /v1/coupons` params: `id`, `name`, `percent_off` | `amount_off`+`currency`, `duration`, `duration_in_months`,
  `max_redemptions`, `redeem_by`, `applies_to[products][]`, `metadata`. Emits `coupon.created`.
- `GET /v1/coupons/{id}` (supports `expand[]=applies_to`). A deleted coupon returns the deleted stub (200) **[decision]**.
- `POST /v1/coupons/{id}` updates ONLY `name` and `metadata`. Any other param -> 400 `parameter_unknown`.
  Emits `coupon.updated`. Updating a deleted coupon -> 404 `resource_missing`.
- `DELETE /v1/coupons/{id}` -> `{id, object:"coupon", deleted:true}`. Emits `coupon.deleted`. See 4.1 for effects.
- `GET /v1/coupons` filters: `created` (int or gt/gte/lt/lte), plus standard pagination. Deleted coupons are excluded.

### Promotion codes
- `POST /v1/promotion_codes` params: `promotion[type]=coupon`, `promotion[coupon]` (required, or legacy `coupon`),
  `code`, `active`, `customer`, `expires_at`, `max_redemptions`, `metadata`, `restrictions[first_time_transaction]`,
  `restrictions[minimum_amount]`, `restrictions[minimum_amount_currency]`. Emits `promotion_code.created`.
- `GET /v1/promotion_codes/{id}` (`expand[]=customer`, `expand[]=promotion.coupon`).
- `POST /v1/promotion_codes/{id}` updates ONLY `active` and `metadata` (Stripe also lets `restrictions.currency_options`
  change; skipped). Emits `promotion_code.updated`.
- `GET /v1/promotion_codes` filters: `active`, `code` (case-insensitive exact), `coupon`, `customer`, `created`.
  This is how a merchant resolves what the customer typed into a box.
- No delete endpoint for promotion codes; archive via `active=false`. No `promotion_code.deleted` event exists.

### Discount deletion
- `DELETE /v1/customers/{id}/discount` -> `{id:"di_...", object:"discount", deleted:true}`; 404 `resource_missing` if none.
  Emits `customer.discount.deleted`.
- `DELETE /v1/subscriptions/{id}/discount` -> same shape. **[decision]** removes all subscription-level discounts and
  returns the first id; item-level discounts are removed by updating the item. Emits one `customer.discount.deleted` per
  removed discount plus `customer.subscription.updated`.
- Deleting never refunds or alters finalized invoices, and never decrements `times_redeemed`.

### Attaching (implemented in M1/M6/M4 controllers via one shared service, see 7)
- Customer create/update: `coupon` or `promotion_code`; `coupon=""` clears.
- Subscription create/update: `discounts[]`, each entry exactly one of `{coupon}`, `{promotion_code}`, `{discount}`
  (an existing discount id already on that customer/subscription). `discounts=""` clears all. Also on `items[n][discounts][]`.
  Update semantics: the array REPLACES the set; omitted existing discounts are removed; omit the param to keep as is.
  Limits: max 20 entries; entries unique; cannot pass a coupon and a promotion code of the same coupon, nor a coupon and an
  existing discount of the same coupon. Updating discounts creates NO proration and no invoice; they take effect on
  the next invoice. (If the same call also changes price/quantity, the proration is computed with the new discounts.)
- Invoice (draft) create/update and invoice items: `discounts[]` same grammar.

## 4. State rules

### 4.1 Coupon validity
`valid` = not deleted AND (`redeem_by` null OR `redeem_by` > now) AND (`max_redemptions` null OR `times_redeemed` <
`max_redemptions`). Computed on read, never stored. Transitions are one-way: valid -> invalid; nothing makes a coupon
valid again (no editing limits).
- `redeem_by` passing blocks NEW redemptions only. An existing `forever` discount keeps applying forever.
- DELETE: soft delete (`deleted_at`). Existing discounts keep applying and keep showing on invoices; no new
  redemption; all of its promotion codes become permanently inactive. Coupon id cannot be re-used **[decision]** (409
  `resource_already_exists`; Stripe allows reuse, we skip it to keep FK integrity).
- Exhaustion/expiry flips are silent except the sweep described in 5.4.

### 4.2 Promotion code `active` (computed + stored flag)
Stored column `active_flag` (default true, user-controlled). Serialised `active` =
`active_flag` AND coupon valid AND (`expires_at` null OR > now) AND (`max_redemptions` null OR `times_redeemed` <
`max_redemptions`).
- Reactivation (`active=true` on update): allowed only if the computed conditions other than `active_flag` all hold;
  otherwise 400 `invalid_request_error` ("promotion code cannot be reactivated"). Expired/exhausted/coupon-invalid codes
  are permanently inactive.
- Code uniqueness: case-insensitively unique among ACTIVE promotion codes within (account, livemode, customer scope):
  at most one active code per lowercase string with `customer` null; at most one active per (string, customer). Different
  customers may share a code. Archiving a code frees the string. Reactivation re-checks uniqueness. Error 400
  `invalid_request_error` "An active promotion code with `code: 'X'` already exists." Enforce inside a transaction
  with a lock on the (account, lower(code)) scope, SQLite/MySQL-portable (no partial unique indexes).
- Creation constraints: coupon must exist and be valid; `expires_at` > now and <= coupon.redeem_by; `max_redemptions` <=
  coupon.max_redemptions; `minimum_amount` and `minimum_amount_currency` both or neither; `customer` must exist.

### 4.3 Discount lifecycle
created (start=now) -> active -> ended. Ended happens when: `end` reached (repeating), consumed (once), or explicitly
deleted. Implement with soft delete (`deleted_at`) so invoices that reference the id still expand it.

## 5. Redemption, application and consumption

### 5.1 Redemption check (`DiscountRedeemer::redeem(...)`, single entry point)
Input: coupon or promotion code, target, customer, context `{currency, first_invoice_subtotal, excluding_subscription_id}`.
Checks in order, each failure a 400 `invalid_request_error` with a distinct `code` and `param`:
1. Resolve: coupon not found/deleted or code not found -> 404 `resource_missing`.
2. Coupon valid (4.1), else `coupon_expired` / `coupon_redemption_limit` (distinct messages).
3. Promotion code active (4.2): inactive flag, expired, exhausted -> `promotion_code_inactive`.
4. Customer restriction: `code.customer` set and != target customer -> `promotion_code_customer_mismatch`.
5. `first_time_transaction`: fails if the customer has any non-draft invoice OR any subscription (any status,
   including canceled and trialing) other than `excluding_subscription_id`. Stripe also counts any initiated payment
   intent; we have no payment intents, so invoices+subscriptions are the equivalent.
6. `minimum_amount`: compare against the pre-discount, pre-tax subtotal of the FIRST invoice of the subscription (a
   preview computed in the same request). Currency must equal `minimum_amount_currency`, else fail. Only checked at
   redemption; later renewals are never re-checked. A trial subscription (first invoice $0) fails it **[decision]**.
7. `amount_off` coupon currency must equal the target currency (subscription/invoice currency, or the customer's
   currency if already set) -> `coupon_currency_mismatch`.
8. Promotion codes with `minimum_amount` or `customer` cannot be attached to subscription items, invoice items, or future
   schedule phases (Stripe restriction) -> 400.
9. Increment atomically inside the surrounding DB transaction:
   `UPDATE coupons SET times_redeemed = times_redeemed + 1 WHERE id=? AND (max_redemptions IS NULL OR times_redeemed <
   max_redemptions)`; zero rows -> redemption limit error. Do the same on the promotion code. Both counters or neither
   (rollback on any failure).
10. Create the Discount row(s).

Passing an existing `discount` id entry is not a redemption: no checks, no counter increments.
`times_redeemed` is never decremented (discount deleted, subscription canceled/incomplete_expired, invoice voided).

### 5.2 Which discounts apply to an invoice
Resolution order for the invoice-level set (first non-empty wins):
1. `invoice.discounts` explicitly set on a draft invoice.
2. For a subscription invoice: the subscription's discounts. If the subscription has none: the customer-level discount.
3. For a non-subscription invoice: the customer-level discount.
Subscription-level discounts therefore shadow the customer discount entirely (they do not stack with it).
Item-level (subscription item or invoice item) discounts always apply to their own lines, in addition to the above.
Prorations are never discounted (`discountable=false`); they are computed from already-discounted state per M6.

A discount is *eligible for an invoice* when `start <= invoice reference time` and (`end` null or reference time <
`end`), where reference time = `period_start` of the subscription cycle line for subscription cycle invoices, else
invoice `created`. Yearly plan + `repeating 4 months`: renewal inside the window discounts the whole year.

### 5.3 Allocation algorithm (deterministic; `DiscountCalculator`, pure function, unit-testable)
Input: ordered lines (`amount`, `discountable`, `product_id`, line-level discounts), invoice-level discounts in array
order, tax mode. Work in integer minor units; keep `remaining[i] = amount_i` for discountable lines with amount > 0 and 0
otherwise (credits/negative lines are never discounted and never reduce the pool).
1. **Line-level pass**: for each line, its own discounts in order, using step 3's rule restricted to that single line.
2. **Invoice-level pass**: for each discount in order (ORDER MATTERS when mixing percent and amount: "20% then $5" !=
   "$5 then 20%"; each discount operates on what remains after the previous ones):
   - eligible lines = `remaining > 0` AND (coupon `applies_to` null OR line's product in `applies_to.products`).
   - No eligible lines -> discount contributes 0 and is NOT consumed (Stripe: no discount when no matching product).
   - `percent_off`: per line `a_i = round_half_up(remaining_i * percent / 100)` (compute with bcmath/integers on
     `percent*100`), capped at `remaining_i`.
   - `amount_off` (coupon currency must equal invoice currency, else skip): `pool = sum(remaining_i)`,
     `total = min(amount_off, pool)`; allocate proportionally: `a_i = floor(total * remaining_i / pool)`, then hand the
     leftover units one at a time to lines by largest fractional remainder (ties: earlier line first). Sum of `a_i`
     must equal `total` exactly. The full `amount_off` is applied on EVERY invoice in the duration window (it is not a
     one-time budget unless duration=once); an amount larger than the pool is clipped, the remainder is lost.
   - `remaining_i -= a_i`; append `{discount: di_id, amount: a_i}` to line `discount_amounts` when `a_i > 0`.
3. `invoice.total_discount_amounts` = per discount sum over lines (omit zeros). Totals:
   `subtotal = sum(line.amount)`; `discounted_i = amount_i - sum(discount_amounts_i)`;
   `total_excluding_tax = sum(discounted_i)`; tax is computed on `discounted_i` (exclusive: added; inclusive: the
   discount reduces the gross and the tax portion is extracted from the discounted gross); `total = total_excluding_tax +
   exclusive tax`, never below 0. Customer balance is applied after this (M1/M4).
4. Recompute on every draft change; when the invoice is finalized the allocation is frozen (lines keep
   `discount_amounts`, invoice keeps `discounts` ids).

### 5.4 Consumption and ending (engine rules, run inside invoice finalize and the `billing:advance` sweep)
- **once**: consumed by the first finalized invoice in which the discount produced `amount > 0` **[decision;
  Stripe's behaviour for $0 trial invoices is unclear, this avoids wasting a code on a $0 trial invoice]**. At that moment
  soft-delete the discount from its owner (subscription/customer `discounts` no longer lists it) while the invoice keeps
  referencing it. Draft invoices and previews never consume. Voiding the invoice later does NOT restore the discount.
- **repeating**: stays until `end`. A sweep (and the check at each finalize) soft-deletes discounts with `end <= now`.
- **forever**: stays until deleted by the merchant or the owner is deleted/canceled.
- Cancelling a subscription: its subscription/item-level discounts are soft-deleted at cancel (final invoice still
  references them). Deleting a customer soft-deletes the customer-level discount.
- Customer-level discount with duration once is consumed by the first invoice (any subscription) that uses it.
- Promotion code/coupon flipping to inactive/invalid through exhaustion or expiry emits `promotion_code.updated` /
  `coupon.updated` once from the sweep with `previous_attributes` **[decision]**. Per-redemption `times_redeemed` bumps do
  not emit events.

## 6. Events (via `EventRecorder`; `data.object` is the object, `data.previous_attributes` on updates)

| Event | When | data.object |
|---|---|---|
| coupon.created | coupon created | coupon |
| coupon.updated | name/metadata change; valid flip from sweep | coupon |
| coupon.deleted | DELETE | coupon (with `deleted` flag set per our event conventions) |
| promotion_code.created | created | promotion_code |
| promotion_code.updated | active/metadata change; permanent deactivation from sweep | promotion_code |
| customer.discount.created | a customer- or subscription-level discount is created | discount |
| customer.discount.updated | customer-level coupon switched | discount (previous_attributes holds old source) |
| customer.discount.deleted | explicit delete, consumption (once), end reached, or owner cancelled/deleted | discount |

Notes: no `promotion_code.deleted`. Item-level, invoice-level and invoice-item-level discounts emit no discount events.
Subscription discount changes also show up as `customer.subscription.updated` with `previous_attributes.discounts`.
Discount events are tenant+livemode scoped like all events.

## 7. Edge cases and gotchas

- Coupons without `applies_to` match every discountable line, including metered and one-off invoice item lines.
- `applies_to` + `once`: if the first invoice contains no matching product the coupon is not consumed (5.4 rule).
- Percent coupon `percent_off=100` yields a $0 invoice: the invoice is created as `paid` immediately only if M4 follows
  the same auto-pay-at-zero rule; the discount itself needs nothing special.
- `redeem_by` vs promo `expires_at`: both are checked at redemption time only; never re-checked on renewals.
- `duration_in_months` window starts at discount `start`, not at the first invoice; backdated subscriptions burn part
  of the window (start = backdated start).
- Promo code `max_redemptions` is independent of the coupon's: both must have room; the lower effectively wins.
- Redeeming the same promotion code twice for the same customer is allowed unless caps/first_time block it; each
  creates a Discount and increments counters.
- Entries in one `discounts[]` must be unique and must not duplicate a coupon through its code (see 3).
- Switching a customer's coupon creates a new Discount and soft-deletes the old one (event `updated`, not
  deleted+created).
- Subscriptions with no discounts and no customer discount produce `discounts: []`, `total_discount_amounts: []`.
- Coupon amount applied to a subscription whose currency is not yet known (customer has no currency): bind to the
  subscription currency once it is set; reject on mismatch.
- Inactive promo codes still show on existing discounts; archiving a code never removes discounts already created.
- Race: concurrent redemption at the cap must yield exactly `max_redemptions` discounts (the conditional UPDATE in 5.1).
- Test mode vs live mode are separate namespaces: same coupon id may exist in both; promotion `coupon` references must
  resolve inside the same account+livemode (cross-tenant/cross-mode references behave as 404, never leak).

## 8. Our adaptation (map to docs/PLAN.md)

- **No money movement**: discounts only change invoice amounts. Nothing here touches a payment seam. Minimum-amount
  and first-time checks use invoices/subscriptions we own (no PaymentIntents); "customer has paid before" is derived from
  non-draft invoices and subscriptions, not from merchant-reported payments.
- **Merchant-reported payments** are unaffected: `invoice.payment_requested` payloads carry the already-discounted
  `amount_due`. A once-discount is consumed at *finalize*, not at payment, so a failed payment and later retries never
  re-apply or re-consume it.
- **Tenancy**: tables `coupons`, `promotion_codes`, `discounts` all carry `account_id` + `livemode`, use
  `BelongsToAccount`, and every foreign reference (coupon -> products, code -> coupon/customer, discount -> owner) is
  validated through the scoped queries so a cross-account/mode id is a 404. Coupon id uniqueness is
  `(account_id, livemode, id)`; since Stripe-style ids are caller-chosen strings, use an internal surrogate PK
  (`cpn_row`) and expose the `id` column, or a composite unique key. Unique index on `(account_id, livemode, id)`.
- **Tables** (M3 migrations only; line/invoice columns are added by M4's migrations to avoid conflicts, or M3 adds
  clearly named columns in its own migration if M4 has not shipped):
  - `coupons`: pk, id, account_id, livemode, name, amount_off, percent_off(decimal 5,2), currency, duration,
    duration_in_months, max_redemptions, redeem_by, times_redeemed, applies_to_products (json), metadata (json),
    deleted_at, timestamps.
  - `promotion_codes`: pk, id (`promo_`), account_id, livemode, coupon_pk, code, code_normalized (lowercase), customer_id,
    active_flag, expires_at, max_redemptions, times_redeemed, first_time_transaction, minimum_amount,
    minimum_amount_currency, metadata, timestamps. Index `(account_id, livemode, code_normalized)`.
  - `discounts`: pk, id (`di_`), account_id, livemode, coupon_pk, promotion_code_pk, customer_id, subscription_id,
    subscription_item_id, invoice_id, invoice_item_id, start, end, deleted_at, timestamps. Index per owner column.
  - M4/M6 own: `invoices.discounts` (json of ids), `invoices.total_discount_amounts` (json), `invoice_lines.discounts`,
    `invoice_lines.discount_amounts`, `discountable` flags.
- **Services** (`app/Billing/Services`): `CouponService`, `PromotionCodeService`, `DiscountRedeemer` (5.1),
  `DiscountCalculator` (5.3, pure, no DB), `DiscountLifecycle` (5.4, called by M4 finalize and M9 engine). M4 calls
  only `DiscountCalculator::allocate()` and `DiscountLifecycle::afterFinalize()`; M1/M6 call only `DiscountRedeemer`.
  All status/object changes go through `EventRecorder`.
- **Dashboard (M14)**: coupons list/create (create form hides percent/amount conflicts, no edit except name), promotion
  codes per coupon (generate code, archive toggle, restrictions), customer and subscription "add/remove coupon" actions,
  `times_redeemed / max_redemptions` display, validity badge.
- **Out of scope v1**: `currency_options`, Accounts v2 `customer_account`, Checkout `allow_promotion_codes` UI (M13 will
  call `DiscountRedeemer` with a `checkout_session` target), schedules' per-phase `discounts` (M7 reuses the same grammar
  and service later), customer portal promo entry, pending-update flows, tax-on-discount legal edge cases beyond 5.3.
- **Tests (lean)**: `DiscountCalculator` allocation (percent, amount proportional + rounding sum, applies_to, ordering),
  redemption limits incl. concurrent-cap logic, promo restrictions (customer, first-time, minimum, expiry), once vs
  repeating vs forever consumption across two renewals using `travelTo`, tenancy 404 on foreign ids.
