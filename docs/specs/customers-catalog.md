# Spec: Customers, Catalog (Products, Prices), Tax Rates

Sources: docs.stripe.com API reference (Customer, Customer Balance Transaction, Product, Price, TaxRate; API version
2026-10-28.endive) and the Billing guides (customer balance, tiered pricing, manage prices, tax rates), fetched while
writing (web access worked; some guide pages came back machine-translated into German, so wording was cross-checked
against the English reference). Items marked *(knowledge)* come from prior knowledge, not a fetched page.
Modules: M1 (Customers), M2 (Catalog + tax rates). Conventions (ids, `object`, `livemode`, `metadata`, lists, errors,
idempotency, expand) are in docs/PLAN.md section 2 and are not repeated here.

Legend in field tables: **K** keep, **S** skip in v1 (see section 7 for how skipped params are handled).

---

## 1. Customer

### 1.1 Object (`cus_...`)

| Field | Type | Notes | |
|---|---|---|---|
| id, object, created, livemode, metadata | std | metadata limits per PLAN 2.2 | K |
| name | string<=256, null | full or business name | K |
| email | string<=512, null | no uniqueness constraint; used by `list?email=` and search | K |
| phone | string<=20, null | | K |
| description | string, null | | K |
| address | object, null | `line1,line2,city,state,postal_code,country` (country = ISO-3166 alpha-2), all nullable strings | K |
| shipping | object, null | `{name, phone, address{...}}`; appears on invoices | K |
| preferred_locales | string[] | ordered by preference; default `[]` | K |
| currency | string, null | 3-letter lowercase; the one currency the balance and subscriptions use. Null until set by a balance txn / first invoice or subscription | K |
| balance | int | minor units, in `currency`. **Negative = credit** (reduces next invoice), **positive = debit/owed** (added to next invoice). Counts only amounts not yet applied to an invoice; ignores unpaid invoices | K |
| delinquent | bool, null | see 1.5 | K |
| tax_exempt | enum `none\|exempt\|reverse`, default `none` | `reverse` prints "Reverse charge" on the PDF | K |
| invoice_prefix | string | 1-12 chars `[A-Z0-9]`; auto-generated (8 chars), unique per account+livemode | K |
| next_invoice_sequence | int | suffix of the next invoice number, default 1; number = `{prefix}-{seq padded to 4}`. Ignored when the account uses account-level numbering (PLAN M4 says per-account numbering: the M4 owner decides; keep the columns for parity) | K |
| invoice_settings | object | see 1.2 | K |
| discount | object, null | owned by M3 (coupons); served by the discount service, not stored here | K (M3) |
| test_clock | string, null | M12; accepted on create only, immutable | K (M12) |
| individual_name, business_name | string<=150, null | newer Stripe fields; trivial to keep | K |
| tax_ids | list (expand) | see 1.4 | K (P1) |
| tax (expand), cash_balance, invoice_credit_balance, sources, default_source, subscriptions, marketing_attributions, customer_account | | automatic tax, cash/multi-currency credit, payment sources | S |

`subscriptions` is not part of the default response in the current API; do not embed it. `expand[]` for v1: `test_clock`,
`tax_ids`; `subscriptions` is P2.

### 1.2 `invoice_settings`

```
invoice_settings: {
  custom_fields: [{name<=40, value<=140}] | null      // max 4
  default_payment_method: string | null               // opaque merchant reference, no PaymentMethod objects
  footer: string<=5000 | null
  rendering_options: {amount_tax_display: "exclude_tax" | "include_inclusive_tax"} | null
}
```
Always returned as an object with all four keys (null when unset). Update merges nested keys; an empty string
(form) or `null` (JSON) unsets a key.

### 1.3 Endpoints

| Method + path | Params / behavior |
|---|---|
| `POST /v1/customers` | all K fields plus `balance` (int; creates an `initial` balance txn when non-zero), `tax_id_data[]` (`[{type,value}]`), `test_clock`, `tax_exempt`, `next_invoice_sequence`. Nothing is required: an empty body creates a customer |
| `GET /v1/customers/{id}` | returns the deleted stub (1.6) if deleted; 404 only for unknown ids or other accounts |
| `POST /v1/customers/{id}` | partial update; same fields as create except `test_clock` and `tax_id_data`; `balance` is rejected on update (400, use balance transactions) so the ledger stays the single source of truth |
| `DELETE /v1/customers/{id}` | see 1.6 |
| `GET /v1/customers` | filters `email` (exact, case-insensitive), `created` (`gt,gte,lt,lte` or int), `test_clock`; standard pagination; deleted customers excluded |
| `GET /v1/customers/search` | `query` required, `limit` 1-100, `page` cursor; returns `{object:"search_result", data, has_more, next_page, url}`; see 1.7 |

Validation: `email` must contain `@` (Stripe validates loosely); `address.country` two letters; `currency` a supported
3-letter code; `invoice_prefix` matches `^[A-Z0-9]{1,12}$` and is unique per account+livemode (400, param
`invoice_prefix`); `preferred_locales` array of strings.

### 1.4 Customer tax IDs (P1) *(knowledge)*
`GET|POST /v1/customers/{id}/tax_ids`, `GET|DELETE /v1/customers/{id}/tax_ids/{taxid}`. Object `txi_...`:
`{id, object:"tax_id", country, created, customer, livemode, type, value, verification:{status,verified_address,verified_name}}`.
`type` is from Stripe's list (`eu_vat, gb_vat, us_ein, au_abn, in_gst, ...`); we accept any `[a-z_]{2,40}` and do **no**
verification (`verification.status = "unavailable"`). Max 5 per customer. Events: `customer.tax_id.created|deleted`.
Printed in the invoice PDF header.

### 1.5 `delinquent`
Tracks the most recent invoice state change: an automatic payment failure or passing `due_date` sets `true`; paying an
invoice or marking it uncollectible **via the API** sets `false`. An invoice made uncollectible by dunning does **not**
reset it. Paying or marking *any* of the customer's invoices (not only the latest subscription one) sets false. Stripe
tells users to rely on `subscription.status`; we still maintain the flag (the M9 engine writes it).

### 1.6 Delete
Irreversible. Immediately cancels all non-canceled subscriptions (each emits `customer.subscription.deleted`; plain
cancel, no proration invoice), drops payment details, and blocks further operations (create subscription / invoice item /
balance txn on it returns 400, code `resource_missing`, message "No such customer", param `customer`). Response
`{id, object:"customer", deleted:true}`. **Deleted customers can still be retrieved** (same stub) so history is
traceable; invoices, balance txns and events stay readable. Implementation: soft delete (`deleted_at`); `GET` returns
the stub; lists and search exclude them.

### 1.7 Search *(knowledge)*
Query language: `field:'value'` (exact, case-insensitive), `field~'sub'` (substring, min 3 chars), comparators
`> < >= <=` on numeric/time fields (`created`), `metadata['key']:'value'`, `-field:'x'` negation, clauses joined by `AND`
or `OR` (not mixed in one query), max 10 clauses, `field:null` for null checks. Fields: customers `email, name, phone,
metadata, created`; products `active, description, metadata, name, shippable, url, created`; prices `active, currency,
lookup_key, metadata, product, type, created`. Stripe's search is eventually consistent (about 1 min); ours queries the DB
directly and is consistent. Parse into a tiny AST in `app/Billing/Support/SearchQuery.php`; unknown field -> 400
`invalid_request_error`.

### 1.8 Customer balance transactions (`cbtxn_...`)

| Field | Type | Notes |
|---|---|---|
| id, object, created, livemode, metadata (nullable) | std | |
| amount | int | **negative = credit to the customer, positive = debit** |
| ending_balance | int | customer `balance` after this txn |
| currency | string | |
| customer | string (expandable) | |
| description | string<=350, null | |
| invoice | string, null (expandable) | related invoice |
| credit_note | string, null (expandable) | related credit note |
| type | enum | below |
| checkout_session | string, null | S |

Types implemented: `adjustment` (API-created; the **only** type a client may create), `initial` (customer created with a
non-zero `balance`), `applied_to_invoice` (balance consumed when an invoice is finalized), `unapplied_from_invoice`
(reversal when such an invoice is voided), `credit_note` (M5 credit to balance), `invoice_overpaid` (merchant reported
a payment larger than `amount_due`; the difference is credited, so the amount is negative). Skipped: `invoice_too_small`,
`invoice_too_large`, `unspent_receiver_credit`, `migration`, `checkout_session_*` (no processor limits, no sources, no
legacy balance).

Endpoints: `POST /v1/customers/{id}/balance_transactions` (`amount` int required, `currency` required, `description`,
`metadata`), `GET /v1/customers/{id}/balance_transactions` (newest first), `GET .../{cbtxn}`, `POST .../{cbtxn}` (updates
**only** `description` and `metadata`). No delete. To reverse a txn, create the opposite one (the ledger is immutable).

Rules:
- Create inside a DB transaction with `lockForUpdate` on the customer row: `ending_balance = balance + amount`; update `customer.balance`; insert txn. Never recompute the balance outside the lock.
- If `customer.currency` is null it takes the txn currency; a different currency afterwards is a 400 (`invalid_request_error`, code `currency_mismatch`). One currency per customer in v1.
- Reject `amount = 0` (our choice; Stripe is lenient).
- Emits `customer.updated` with `previous_attributes: {balance: <old>}` *(knowledge; there is no balance-transaction event)*.
- `balance` on customer create writes an `initial` txn. It needs a currency: take `currency` from the request if present, else the account default currency from billing settings.

**Invoice application** (consumed by M4, written here so both sides agree). Applied only when an invoice is
**finalized**, never to drafts and never retroactively to open invoices (editing an open invoice re-applies). The
currency must match the invoice. With `b = customer.balance` at finalize time:
- `b > 0` (customer owes): the whole debit is added (`starting_balance = b`, `amount_due += b`), txn `applied_to_invoice` with amount `-b`, ending balance 0.
- `b < 0` (credit): applied up to the invoice total: `applied = min(-b, total_after_tax)`, `amount_due = total - applied`, txn amount `+applied`; leftover credit stays on the customer. Invoice stores `starting_balance = b`, `ending_balance = b + applied`.
- The debit-direction wording in the guide page we fetched was ambiguous; the semantics above are the logically consistent reading.
- Voiding an invoice that applied balance writes `unapplied_from_invoice` with the exact opposite amount.

---

## 2. Product (`prod_...`)

### 2.1 Object

| Field | Type | Notes | |
|---|---|---|---|
| id, object, created, updated, livemode, metadata | std | `updated` is a product-specific timestamp | K |
| name | string, required | customer-visible | K |
| active | bool, default true | | K |
| description | string, null | | K |
| default_price | string, null (expandable) | id of an **active** price belonging to this product | K |
| images | string[] | max 8 URLs | K |
| marketing_features | `[{name}]` | max 15 entries *(name<=80 knowledge)* | K |
| statement_descriptor | string<=22, null | forbids `< > \ " '`, needs a letter, uppercased, ASCII only | K (display only) |
| unit_label | string<=12, null | printed on invoices ("per seat") | K |
| url | string, null | | K |
| tax_code, tax_details | | Stripe Tax only | S |
| shippable, package_dimensions | | physical goods | S |

### 2.2 Endpoints
`POST /v1/products` (`name` required; optional custom `id`, unique per account+livemode, `[A-Za-z0-9_-]{1,64}`;
`default_price_data` creates a price and makes it the default: Price create params minus `product`), `GET /v1/products/{id}`,
`POST /v1/products/{id}` (create fields except `id` and `default_price_data`; `default_price` accepted here),
`GET /v1/products` (filters `active`, `ids[]`, `shippable`, `url`, `created`), `GET /v1/products/search`,
`DELETE /v1/products/{id}`.

### 2.3 Rules and state
- `active` true <-> false is the only lifecycle (archive/unarchive). Archived products cannot be added to **new** subscriptions, invoices or checkout; existing subscriptions keep running until canceled. Archiving a product does not change its prices' own `active` flag.
- **Delete** is allowed only when the product has **no prices at all** (any price ever created blocks it, because prices cannot be deleted via the API). Otherwise 400 `invalid_request_error`: "This product cannot be deleted because it has one or more user-created prices." Success response `{id, object:"product", deleted:true}`; the row is hard-deleted afterwards and retrieve returns 404.
- `default_price` must be an active price of the same product, else 400. Archiving the current default price is refused (400) until another default is set or the default is unset *(knowledge)*.
- Events: `product.created`, `product.updated` (with `previous_attributes`), `product.deleted`. Creating a product with `default_price_data` emits `product.created`, `price.created`, then `product.updated` (default_price set), in that order.

---

## 3. Price (`price_...`)

### 3.1 Object

| Field | Type | Notes | |
|---|---|---|---|
| id, object, created, livemode, metadata | std | | K |
| product | string (expandable) | required on create | K |
| active | bool, default true | archive flag | K |
| currency | string | lowercase 3-letter, immutable | K |
| type | enum `one_time\|recurring` | derived: `recurring` present => recurring | K |
| billing_scheme | enum `per_unit\|tiered`, default `per_unit` | | K |
| unit_amount | int, null | minor units; only `per_unit`; `0` allowed (free) | K |
| unit_amount_decimal | decimal string, null | up to 12 decimal places; send only one of the two; both are returned | K |
| tiers_mode | `graduated\|volume`, null | required when tiered | K |
| tiers | array, null (**expand only**) | 3.3 | K |
| transform_quantity | `{divide_by:int>=1, round:"up"\|"down"}`, null | cannot combine with tiers | K |
| recurring | object, null | 3.2 | K |
| lookup_key | string<=200, null | unique per account+livemode across all prices | K |
| nickname | string, null | internal | K |
| tax_behavior | enum `inclusive\|exclusive\|unspecified`, default `unspecified` | once inclusive/exclusive it cannot change | K |
| custom_unit_amount | `{enabled, minimum, maximum, preset}`, null | Checkout/payment links only | S |
| currency_options | map (expand) | per-currency amounts/tiers | S (P2) |

### 3.2 `recurring`
`{interval: day|week|month|year (required), interval_count: int>=1 default 1, usage_type: licensed|metered default licensed,
meter: string|null (billing meter id, M8), trial_period_days: null}`. Maximum period three years: `interval_count` <= 3
(year), 36 (month), 156 (week), 1095 (day, *knowledge*). `usage_type=metered` requires `meter` on new prices (legacy
`aggregate_usage` is skipped; M8 owns meters). One-time prices omit `recurring`; they are used for invoice items and
one-off lines. `trial_period_days` is returned null and not accepted on create.

### 3.3 Tiers

```
tiers[n]: { up_to: int | "inf", unit_amount?: int, unit_amount_decimal?: decimal, flat_amount?: int, flat_amount_decimal?: decimal }
```
Validation: `billing_scheme=tiered` requires `tiers` (>= 1, max 250 *(knowledge)*) and `tiers_mode`, and forbids
price-level `unit_amount*`. `up_to` values strictly ascending positive ints; **the last tier must be `"inf"`** and only
the last. A tier's lower bound = previous `up_to` + 1. Each tier needs `unit_amount` or `flat_amount` (either, or both);
the `_decimal` variants are mutually exclusive with their int twin. Tiers are returned only with `expand[]=tiers`.

### 3.4 Amount computation
Single pure function `PriceCalculator::amount(Price, int|string $quantity): int` (used by M4, M6, M8 and the dashboard
preview). Quantity is the licensed `quantity`, or for metered prices the aggregated usage of the period (M8 supplies it).
Use decimal-safe math (bcmath, or integers scaled by 1e12); round **once per line**, half away from zero, to a whole
minor unit.

1. **per_unit**: `q = quantity`; with `transform_quantity`: `q = ceil(quantity/divide_by)` for `up`, `floor(...)` for `down` (package pricing: 25.00 per 5 units, 8 units, round up -> 2 packages -> 50.00); `amount = round(q * unit_amount_decimal)`. Example: `unit_amount_decimal=0.05`, quantity 30 -> 1.5 -> 2.
2. **tiered, volume**: pick the single tier containing the quantity (first tier with `quantity <= up_to`); `amount = quantity*unit_amount + flat_amount` (missing parts 0). Tiers 1-5@700, 6-10@650, 11+@600: q=5 -> 3500, q=6 -> 3900, q=20 -> 12000. With flats (5@500+1000, 10@400+2000, 15@300+3000, 20@200+4000, inf@100+5000), q=12: `12*300 + 3000 = 6600`.
3. **tiered, graduated**: sum over every tier with at least one unit of `units_in_tier*unit_amount + flat_amount` (flat charged once per tier reached). Same plain tiers: q=6 -> 5*700 + 650 = 4150; q=20 -> 3500 + 3250 + 6000 = 12750. Flat example q=12: `(5*500+1000) + (5*400+2000) + (2*300+3000) = 11100`.
4. **quantity = 0** (both modes): Stripe always bills the **first tier's flat_amount** and nothing else. To bill 0 at zero usage, define a first tier `up_to=1` with `unit_amount` equal to the fee and no `flat_amount`.
5. Tiers cannot be combined with `transform_quantity` (400). Tiered + `usage_type=metered` uses the period total, never per event.
6. Rounding is per invoice line item, never per tier and never after summing lines. Amounts are in the price currency.

### 3.5 Endpoints
`POST /v1/prices` (`currency` required; `product` **or** `product_data{name, active, metadata, statement_descriptor,
unit_label}` which creates the product too; `unit_amount|unit_amount_decimal` required unless tiered; `transfer_lookup_key`
bool), `GET /v1/prices/{id}`, `POST /v1/prices/{id}` (3.6), `GET /v1/prices` (filters `active`, `currency`, `product`, `type`,
`created`, `lookup_keys[]` max 10, `recurring[interval]`, `recurring[usage_type]`), `GET /v1/prices/search`. **No DELETE.**

### 3.6 Immutability and archive
After creation only these may change: `active`, `metadata`, `nickname`, `lookup_key`, `tax_behavior` (only
`unspecified` -> `inclusive|exclusive`), plus the `transfer_lookup_key` flag. Amount, currency, tiers, recurring, product
and scheme are fixed: to change a price, create a new one, move subscriptions over, archive the old one. Archived price
(`active=false`): cannot be used for new subscriptions, items, invoice items or checkout; existing subscriptions keep
it and keep renewing; it can be unarchived. Using an inactive price -> 400 `invalid_request_error` ("The price specified is
inactive."); same for a price whose product is inactive.

### 3.7 `lookup_key`
Unique per (account, livemode) across all prices, active or not. Using a key already taken -> 400 ("A price with this
lookup key already exists") unless `transfer_lookup_key=true`, which atomically nulls the key on the old price and
assigns it to the target (both emit `price.updated`). Lookup: `GET /v1/prices?lookup_keys[]=a&lookup_keys[]=b`.
Subscription items still take a price **id** only.

### 3.8 Events
`price.created`, `price.updated` (with `previous_attributes`; archiving is an update). `price.deleted` is never emitted.

---

## 4. Tax rate (`txr_...`)

### 4.1 Object

| Field | Type | Notes | |
|---|---|---|---|
| id, object, created, livemode, metadata | std | | K |
| display_name | string<=50, required | shown on invoice, PDF, hosted page ("VAT") | K |
| description | string, null | internal only | K |
| jurisdiction | string<=50, null | printed on invoice; reporting label | K |
| percentage | number, required | percent out of 100, up to 4 decimals (9.975) | K |
| inclusive | bool, required | | K |
| active | bool, default true | false = archived | K |
| country, state | string, null | ISO-3166-1 alpha-2 / ISO-3166-2 sub-code without country prefix | K (display + filter) |
| tax_type | enum or null | Stripe's list: `vat, gst, hst, pst, qst, igst, jct, rst, sales_tax, service_tax, ...` (about 25 values); we accept that list | K |
| effective_percentage, flat_amount, rate_type, jurisdiction_level | | Stripe Tax only | S |

Store `percentage` as `decimal(8,4)`; the API returns a JSON number.

### 4.2 Endpoints
`POST /v1/tax_rates` (`display_name`, `inclusive`, `percentage` required), `GET /v1/tax_rates/{id}`,
`POST /v1/tax_rates/{id}`, `GET /v1/tax_rates` (filters `active`, `inclusive`, `created`). No delete.
Update accepts only `active, description, display_name, jurisdiction, metadata`. `percentage`, `inclusive`, `country`,
`state` (and `tax_type`) are immutable so existing invoices and subscriptions are unaffected; to change them create a new rate and
archive the old one. Events: `tax_rate.created`, `tax_rate.updated`.

### 4.3 Applying tax rates (consumed by M4/M6)
- **Attachment**: `default_tax_rates` on subscription and invoice; `tax_rates` on a subscription item, invoice item or invoice line. An item-level list **replaces** (does not add to) the invoice/subscription default for that line. Max 10 rates per item. Archived rates cannot be newly attached but keep working where already set.
- **Snapshot**: invoice lines copy the rate at invoice creation (`tax_amounts[]: {amount, inclusive, tax_rate, taxable_amount}`); invoice `total_tax_amounts[]` aggregates per rate. Editing a rate later never changes finalized invoices (rates are immutable anyway apart from the label fields).
- **Order of operations per line**: line amount -> subtract discounts (coupons always apply **before** exclusive tax; for inclusive rates the discount reduces the gross amount first and tax is extracted from what remains) -> tax.
- **Exclusive**: `tax = round(discounted * pct/100)`; line total = discounted + tax. 25% on 5.00 -> tax 1.25, total 6.25.
- **Inclusive**: `tax = discounted - discounted/(1 + pct/100)` rounded; line total = discounted; taxable base = discounted - tax. 25% inclusive on 5.00 -> tax 1.00, base 4.00.
- **Mixed inclusive `i` and exclusive `e` on one line**: `incl = discounted - discounted/(1+i)`; `excl = (discounted - incl) * e`; total = discounted + excl. Example: 4.50 discounted, 5% incl, 7% excl -> incl 0.21, base 4.29, excl 0.30, total 4.80.
- Several rates of one kind are all computed on the same base (not compounded).
- **Customer `tax_exempt = exempt|reverse`**: tax amount is 0 on every line. For **inclusive** rates the customer pays the unit price **minus** the tax that would have been included (10% inclusive on 100.00 -> pays 90.91, tax 0); for exclusive rates they pay the net amount. The would-be tax is computed first, then removed.
- **Rounding mode**: account billing setting `tax_rounding` = `line_item` (default: round each line's tax to the smallest currency unit, then sum) or `invoice` (sum unrounded taxable amounts per rate, apply the rate once, round once). Example 10% inclusive on 1000.00 + 50.00: line-level 90.91 + 4.55 = 95.46; invoice-level 95.45. Round half away from zero; zero-decimal currencies round to whole units.
- Price `tax_behavior` is informational for manual rates: we do not reject a mismatch with an attached rate (Stripe enforces it only with Stripe Tax).

---

## 5. Event types emitted by this area

`customer.created`, `customer.updated` (with `previous_attributes`, including balance changes), `customer.deleted`,
`customer.tax_id.created|deleted`, `product.created|updated|deleted`, `price.created|updated`,
`tax_rate.created|updated`. `data.object` is the full object; `customer.deleted` carries the last full snapshot.
Recorded through `EventRecorder` inside the same DB transaction as the change.

## 6. Gotchas to code against

1. Customer `balance` sign: credit is **negative**. Balance txn `amount` uses the same sign.
2. A balance txn never touches an open or paid invoice; the balance is only read at finalize.
3. `GET` on a deleted customer succeeds with the stub; any write returns "No such customer".
4. Unsetting: JSON `null` or form-encoded empty string clears a nullable field; `metadata[key]=` removes one key, `metadata=` clears all.
5. `tiers` and `currency_options` are absent from responses unless expanded.
6. Every per-unit price returns both `unit_amount` (null when fractional) and `unit_amount_decimal`.
7. A product can have many active prices; exactly one (or none) is `default_price`.
8. Test and live catalogs are independent data sets; copying is an explicit dashboard action, never automatic.
9. Price immutability keeps history reproducible: invoice lines must store the computed amount and the `price` id and must never recompute from the live price.
10. Inline `price_data` (used by subscriptions/invoice items, M4/M6) creates a price with `active=false` by default; reuse the same `PriceService`.

## 7. Our adaptation (maps onto docs/PLAN.md)

- **Tenancy**: `customers, products, prices, tax_rates, customer_balance_transactions, customer_tax_ids` carry `account_id` + `livemode` and use `BelongsToAccount`. Uniques are scoped: `(account_id, livemode, lookup_key)`, `(account_id, livemode, invoice_prefix)`, custom product ids per account+livemode. A price may only reference a product of the same account+mode (checked in the service, not only by FK).
- **Ids and storage**: `cus_`, `prod_`, `price_`, `txr_`, `cbtxn_`, `txi_` via `HasPrefixedId`; custom product ids allowed. Money columns `bigInteger`; `unit_amount_decimal`, `flat_amount_decimal` and tier amounts stored as `decimal(24,12)` or strings; never floats.
- **No money movement**: no payment methods, sources, cash balance, `default_source`, `payment_method` or `source` on customer create. `invoice_settings.default_payment_method` is an opaque merchant string. Customer `balance` is a bookkeeping ledger read and written only through `CustomerBalanceService` (locks the customer row, always writes a txn).
- **Merchant-reported payments (M9)**: an over-reported payment writes an `invoice_overpaid` credit; `delinquent` becomes true when the engine moves a subscription to `past_due`/invoice overdue and false when an invoice is paid or marked uncollectible by an API call (1.5).
- **Services**: `CustomerService`, `CustomerBalanceService`, `ProductService`, `PriceService` (validation, `lookup_key` transfer, inline price creation), `TaxRateService`, plus pure `PriceCalculator` (3.4) and `TaxCalculator` (4.3) in `app/Billing/Support`. Every mutation records an event.
- **API keys**: restricted-key resource names `customers`, `products`, `prices`, `tax_rates`; balance txns and tax ids use the `customers` scope.
- **Skipped in v1**: Stripe Tax (automatic tax, tax codes), `currency_options`, `custom_unit_amount`, legacy plans and `aggregate_usage`, product shipping fields, customer `tax` location, multi-currency credit balance, cash balance, `invoice_too_small|large` txns, price delete. Accept-and-ignore (no 400, not stored): `tax_code`, `tax_details`, `shippable`, `package_dimensions`, `marketing_attributions`, `payment_method`, `source`. Any other unknown parameter returns 400 `parameter_unknown`.
- **Dashboard (M14)**: customer page shows balance plus ledger, tax ids, invoice settings; catalog pages create products with an inline price, archive/unarchive toggles, a tier editor with live preview via `PriceCalculator`; tax rates list with an archive action; price edit exposes only nickname, metadata, active, lookup_key.
- **Tests (lean)**: Customers (create/update, delete stub, balance ledger sign and currency mismatch, search); Catalog (volume vs graduated vs flat+zero-quantity examples above, transform_quantity up/down, immutability, lookup_key transfer, product delete and default_price rules); Tax (exclusive, inclusive, mixed, line vs invoice rounding, exempt inclusive pull-back).
