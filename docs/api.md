# API reference

Base URL `https://<host>/v1`. The API mirrors Stripe's shapes and naming: prefixed object ids, an `object` field,
unix timestamps, `metadata`, list objects, expandable fields, idempotent POSTs.

The platform **never moves money**. Collection is reported to it: `POST /v1/invoices/{id}/pay` and
`POST /v1/invoices/{id}/payment_failed` (merchant-collected), or by a payment gateway the merchant connected
(customer-present, verified server-to-server). Without any gateway everything keeps working on the reports. Events and webhook signing are in
[webhooks.md](webhooks.md); setup and renewal/dunning behavior are in the [README](../README.md).

- [Conventions](#conventions)
- [Customers](#customers) · [Products](#products) · [Prices](#prices) · [Tax rates](#tax-rates)
- [Coupons](#coupons) · [Promotion codes](#promotion-codes) · [Discounts](#discounts)
- [Invoices](#invoices) · [Invoice items](#invoice-items) · [Credit notes](#credit-notes)
- [Subscriptions](#subscriptions) · [Subscription items](#subscription-items) · [Usage records](#usage-records) · [Subscription schedules](#subscription-schedules)
- [Billing meters](#billing-meters) · [Meter events](#meter-events) · [Meter event summaries](#meter-event-summaries)
- [Payments and refunds](#payments-and-refunds) · [Payment gateways](#payment-gateways) · [Billing settings](#billing-settings) · [Account](#account)
- [Events](#events) · [Webhook endpoints and deliveries](#webhook-endpoints-and-deliveries)
- [Test clocks](#test-clocks) · [Checkout sessions](#checkout-sessions) · [Customer portal](#customer-portal)
- [Inbound payment callbacks](#inbound-payment-callbacks) · [Inbound gateway calls](#inbound-gateway-calls)
- [Restricted key scopes](#restricted-key-scopes)

## Conventions

### Authentication and modes

```
Authorization: Bearer sk_test_...
```

HTTP basic auth with the key as the username also works. Keys are `sk_` (secret) or `rk_` (restricted), `_test` or
`_live`. The key decides the account and the mode; test and live data are completely separate. Missing or invalid keys
get `401`, expired or revoked keys `401 api_key_expired`, a restricted key without the needed scope `403`.

### Request bodies

POST and DELETE accept form-encoded (`application/x-www-form-urlencoded`) or JSON bodies. Nested data uses Stripe's
bracket form: `address[city]=Berlin`, `items[0][price]=price_...`, `metadata[order]=42`. Query strings carry the
parameters of GET requests the same way. Most mutating endpoints reject unknown parameters
(`400 parameter_unknown`); parameters kept only for Stripe compatibility are accepted and ignored.
Updates are `POST /v1/<resource>/{id}` (there is no PUT or PATCH); absent keys stay untouched.

### Ids, amounts, time

Ids are prefixed (`cus_`, `prod_`, `price_`, `sub_`, `si_`, `in_`, `ii_`, `cn_`, `pay_`, `re_`, `evt_`, `we_`, ...).
Amounts are integers in the currency's minor unit. Currencies are lowercase ISO codes. Timestamps are unix seconds.
Deleted objects return `{"id", "object", "deleted": true}`.

### Pagination

List endpoints take `limit` (1-100, default 10), `starting_after`, `ending_before` (an object id; only one of the two)
and `created` (a timestamp meaning `gte`, or `created[gt|gte|lt|lte]`). Results are newest first:

```json
{"object": "list", "data": [], "has_more": false, "url": "/v1/customers"}
```

`GET /v1/customers/search?query=...&limit=&page=` returns `{"object":"search_result","data","has_more","next_page"}`;
pass `next_page` back as `page`.

### Expanding objects

`expand[]=customer` on a retrieve or mutating call replaces an id with the full object. On lists use
`expand[]=data.customer`. Dotted paths are only accepted where listed below; anything else is
`400 parameter_invalid` ("cannot be expanded").

### Errors

```json
{"error": {"type": "invalid_request_error", "code": "parameter_invalid", "message": "...", "param": "amount"}}
```

| Status | `type` | Typical `code` |
|---|---|---|
| 400 | `invalid_request_error` | `parameter_invalid`, `parameter_missing`, `parameter_unknown`, `resource_missing` (unknown body/query reference) |
| 400 | `idempotency_error` | `idempotency_key_mismatch`, `idempotency_key_invalid` |
| 401 | `invalid_request_error` | `api_key_missing`, `api_key_invalid`, `api_key_expired` |
| 403 | `invalid_request_error` | `api_key_permission_denied`, `account_suspended`, `live_mode_not_enabled` (live key on an account not yet approved for live) |
| 404 | `invalid_request_error` | `resource_missing` (unknown id in the URL path), `url_invalid` |
| 409 | `invalid_request_error` | `state_conflict` (object not in a state that allows the action), `idempotency_key_in_use` |
| 429 | `invalid_request_error` | `rate_limit` (see `Retry-After`) |
| 5xx | `api_error` | |

An unknown, cross-account or cross-mode id in the URL path is `404 resource_missing`. The same id sent as a body or query
parameter (`customer`, `price`, `coupon`, `subscription`, `test_clock`, ...) is `400 resource_missing` with `param` set and
message `No such <object>: '<id>'`. Cross-account and unknown ids are indistinguishable in both cases.

### Idempotency

Send `Idempotency-Key: <1-255 chars>` on any POST or DELETE. The first 2xx result is stored for 24 hours and replayed
for the same key (response header `Idempotent-Replayed: true`). The same key with different parameters or a different
path is `400 idempotency_error`; a key whose first request is still running is `409 idempotency_key_in_use`. Failed
(non-2xx) requests are not stored, so the same key can be retried. Keys are scoped to the account and mode.

### Request-Id

Every response carries `Request-Id: req_...`. It is also stored in the dashboard request log (method, path, status,
key prefix, duration, idempotency key). Quote it when asking for support.

### Metadata

`metadata` is a flat map of strings on most objects: at most 50 keys, key up to 40 characters, value up to 500
characters. On update, keys merge: a key is set by sending it, removed by sending it empty, and an empty `metadata` clears everything.

### Rate limits

By default 100 requests per second per API key, with test and live keys limited separately
(`BILLING_RATE_LIMIT_TEST`, `BILLING_RATE_LIMIT_LIVE`). Beyond that the API answers `429` with `Retry-After`
(seconds). Unauthenticated hosted pages and the inbound callback endpoint have their own per-IP throttles.

### Test clocks

In test mode, requests that touch an object attached to a test clock (through the route, or a `customer`,
`subscription`, `invoice` or `test_clock` parameter) run at the clock's frozen time. See [Test clocks](#test-clocks).
The hosted checkout page and the customer portal also run at the frozen time of their customer's clock.

---

## Customers

Scopes: `customers`. Object `customer` (`cus_`). Beyond Stripe: `dunning_policy` (create and update; empty to unset),
used by the customer's subscriptions that have none of their own.

| Method and path | Description |
|---|---|
| `GET /v1/customers` | List. Filters: `email`, `external_id`, `test_clock` (default lists customers without a clock). Expand `data.test_clock`. |
| `GET /v1/customers/search` | Search by `query` (required), `limit`, `page`. |
| `POST /v1/customers` | Create. |
| `GET /v1/customers/{id}` | Retrieve; a deleted customer returns `deleted: true`. Expand `test_clock`, `tax_ids`. |
| `POST /v1/customers/{id}` | Update. `balance` cannot be updated here; the currency cannot change once set. |
| `DELETE /v1/customers/{id}` | Delete. |
| `GET /v1/customers/{id}/balance_transactions` | List balance transactions. Expand `data.customer`, `data.invoice`. |
| `POST /v1/customers/{id}/balance_transactions` | Create `amount` (required, negative credits the customer, positive debits), `currency` (required), `description`, `metadata`. |
| `GET /v1/customers/{id}/balance_transactions/{cbtxn}` | Retrieve. |
| `POST /v1/customers/{id}/balance_transactions/{cbtxn}` | Update `description`, `metadata`. |
| `DELETE /v1/customers/{id}/discount` | Remove the customer-level discount (scope `customers` write). |
| `GET /v1/customers/{id}/tax_ids` | List tax IDs (object `tax_id`, `txi_`). |
| `POST /v1/customers/{id}/tax_ids` | Create: `type` (required, e.g. `eu_vat`, `gb_vat`), `value` (required). Max 5 per customer. Event `customer.tax_id.created`. |
| `GET /v1/customers/{id}/tax_ids/{txi}` | Retrieve. |
| `DELETE /v1/customers/{id}/tax_ids/{txi}` | Delete. Event `customer.tax_id.deleted`. |

Create/update fields: `name`, `email`, `phone`, `description`, `individual_name`, `business_name`, `external_id`,
`address{line1,line2,city,state,postal_code,country}`, `shipping{name,phone,address}`, `preferred_locales[]`,
`tax_exempt` (`none|exempt|reverse`), `invoice_prefix` (`[A-Z0-9]{1,12}`, unique), `next_invoice_sequence`
(both stored for Stripe parity only: invoice numbers always come from the account-wide `invoice_prefix` and sequence),
`invoice_settings{custom_fields[{name,value}] (max 4), default_payment_method, footer, rendering_options{amount_tax_display}}`,
`metadata`, `currency`. Create only: `balance` (initial, integer), `test_clock` (test mode).
Customer balance is applied to the next finalized invoice automatically.

## Products

Scopes: `products`. Object `product` (`prod_`).

| Method and path | Description |
|---|---|
| `GET /v1/products` | List. Filters: `active`, `ids[]` (max 100), `url`. Expand `data.default_price`. |
| `GET /v1/products/search` | Search: `query` (required; fields `name`, `description`, `url`, `active`, `metadata['k']`, `created`), `limit`, `page`. |
| `POST /v1/products` | Create: `name` (required), `id` (custom, `[A-Za-z0-9_-]{1,40}`), `active`, `description`, `images[]`, `marketing_features[{name}]`, `statement_descriptor`, `unit_label`, `url`, `metadata`, `default_price_data`. |
| `GET /v1/products/{id}` | Retrieve. Expand `default_price`. |
| `POST /v1/products/{id}` | Update the same fields plus `default_price`. |
| `DELETE /v1/products/{id}` | Delete (rejected while the product has prices; archive with `active=false` instead). |

## Prices

Scopes: `prices`. Object `price` (`price_`). Prices are immutable apart from the fields listed under update.

| Method and path | Description |
|---|---|
| `GET /v1/prices` | List. Filters: `active`, `currency`, `product`, `type` (`one_time|recurring`), `lookup_keys[]` (max 10), `recurring[interval]`, `recurring[usage_type]`. Expand `data.product`, `data.tiers`. |
| `GET /v1/prices/search` | Search: `query` (required; fields `lookup_key`, `nickname`, `currency`, `product`, `type`, `active`, `metadata['k']`, `created`), `limit`, `page`. |
| `POST /v1/prices` | Create. |
| `GET /v1/prices/{id}` | Retrieve. Expand `product`, `tiers`. |
| `POST /v1/prices/{id}` | Update only `active`, `metadata`, `nickname`, `lookup_key`, `transfer_lookup_key`, `tax_behavior`. |

Create: `currency` (required), `product` or `product_data`, `billing_scheme` (`per_unit|tiered`), `unit_amount` or
`unit_amount_decimal`, `tiers_mode` (`graduated|volume`), `tiers[{up_to ("inf" or integer), unit_amount, flat_amount}]`,
`transform_quantity{divide_by, round (up|down)}`, `recurring{interval (day|week|month|year), interval_count, usage_type (licensed|metered), meter, aggregate_usage}`,
`lookup_key`, `transfer_lookup_key`, `nickname`, `tax_behavior` (`inclusive|exclusive|unspecified`), `metadata`, `active`.
A metered price references a billing meter through `recurring[meter]` (see [Billing meters](#billing-meters)). A metered
price without a meter is billed from [usage records](#usage-records) by `recurring[aggregate_usage]`: `sum` (default),
`max`, `last_during_period` or `last_ever`; it cannot be combined with `recurring[meter]`.

## Tax rates

Scopes: `tax_rates`. Object `tax_rate` (`txr_`).

| Method and path | Description |
|---|---|
| `GET /v1/tax_rates` | List. Filters: `active`, `inclusive`. |
| `POST /v1/tax_rates` | Create: `display_name`, `percentage` (0-100, up to 4 decimals), `inclusive` (all required), `country`, `state`, `tax_type`, `description`, `jurisdiction`, `metadata`, `active`. |
| `GET /v1/tax_rates/{id}` | Retrieve. |
| `POST /v1/tax_rates/{id}` | Update `active`, `description`, `display_name`, `jurisdiction`, `metadata` (percentage and inclusive are fixed). |

Attach rates through `default_tax_rates[]` (invoice, subscription) or `tax_rates[]` (items, invoice items).

## Coupons

Scopes: `coupons`. Object `coupon`; the id is the optional custom `id` you create it with.

| Method and path | Description |
|---|---|
| `GET /v1/coupons` | List. Expand `data.applies_to`. |
| `POST /v1/coupons` | Create. |
| `GET /v1/coupons/{id}` | Retrieve. |
| `POST /v1/coupons/{id}` | Update `name`, `metadata`. |
| `DELETE /v1/coupons/{id}` | Delete (existing discounts keep working). |

Create: `id`, `name` (max 40), exactly one of `percent_off` (0-100, 2 decimals) or `amount_off` (with `currency`),
`duration` (`once|repeating|forever`), `duration_in_months` (for `repeating`), `max_redemptions`, `redeem_by`,
`applies_to{products[]}`, `metadata`.

## Promotion codes

Scopes: `promotion_codes`. Object `promotion_code` (`promo_`).

| Method and path | Description |
|---|---|
| `GET /v1/promotion_codes` | List. Filters: `active`, `code`, `coupon`, `customer`. Expand `data.customer`, `data.promotion.coupon`. |
| `POST /v1/promotion_codes` | Create: `coupon` (or `promotion{type:coupon, coupon}`), `code` (letters, digits, dashes; generated when omitted), `active`, `customer`, `expires_at`, `max_redemptions`, `restrictions{first_time_transaction, minimum_amount, minimum_amount_currency}`, `metadata`. |
| `GET /v1/promotion_codes/{id}` | Retrieve. |
| `POST /v1/promotion_codes/{id}` | Update `active`, `metadata`. |

## Discounts

A discount is a coupon applied to a customer or subscription. Apply it with `coupon`, `promotion_code` or
`discounts[][coupon|promotion_code]` when creating or updating a subscription or invoice.

| Method and path | Description |
|---|---|
| `DELETE /v1/customers/{id}/discount` | Remove the customer discount (emits `customer.discount.deleted`). |
| `GET /v1/subscriptions/search` | Search with `query` (required), `limit`, `page`. Fields: `status`, `customer`, `collection_method`, `currency`, `price`, `description` (`~` substring), `metadata['k']`, `created` (`>`, `>=`, `<`, `<=`); `-` negates, `null` matches empty, clauses joined by `AND` or `OR` (not both, max 10). Example: `status:'past_due' AND metadata['plan']:'gold'`. |
| `POST /v1/subscriptions/{id}/pause` | Pause an `active` or `trialing` subscription (`409 subscription_not_pausable` otherwise): status becomes `paused` and `customer.subscription.paused` is emitted. Full freeze until `resume`: no period rolls, invoices, `invoice.upcoming`, `trial_will_end` or schedule phase changes, and no payment requests or dunning on its open invoices (`request_payment` answers `409`). Params: `proration_behavior` (`create_prorations` default: the unused rest of the paid period becomes a pending credit for the first invoice after resume; `none`: no credit), `resumes_at` (resume automatically). Usage records are rejected while paused; meter events are accepted but not billed. The response carries `paused_at` and `pause_resumes_at`. |
| `DELETE /v1/subscriptions/{id}/discount` | Remove the subscription discount (scope `subscriptions` write). |

## Invoices

Scopes: `invoices`. Object `invoice` (`in_`). Status: `draft`, `open`, `paid`, `void`, `uncollectible`.
`collection_method` is `charge_automatically` (the merchant is asked to charge via `invoice.payment_requested` and
reports back) or `send_invoice` (the customer pays a hosted page at `/i/{token}`, due in `days_until_due`).

| Method and path | Description |
|---|---|
| `GET /v1/invoices` | List. Filters: `customer`, `subscription`, `status`, `collection_method`, `due_date` (timestamp or `[gt|gte|lt|lte]`). Expand `data.customer`, `data.payments`. |
| `GET /v1/invoices/search` | Search with `query` (required), `limit`, `page`. Fields: `status`, `customer`, `subscription`, `currency`, `number` (`~` substring), `metadata['k']`, and `total` and `created` (`:`, `>`, `>=`, `<`, `<=`); `-` negates, `null` matches empty, clauses joined by `AND` or `OR` (not both, max 10). Example: `status:'open' AND total>10000`. Expand `data.customer`, `data.payments`. |
| `POST /v1/invoices` | Create a draft. `customer` required. |
| `GET /v1/invoices/{id}` | Retrieve. Expand `customer`, `payments`. |
| `POST /v1/invoices/{id}` | Update a draft (customer, currency, subscription and `pending_invoice_items_behavior` are fixed). |
| `DELETE /v1/invoices/{id}` | Delete a draft. |
| `GET /v1/invoices/{id}/lines` | List line items. |
| `POST /v1/invoices/{id}/lines/{il}` | Update a draft line: `description`, `metadata`, `period{start,end}`, `quantity`, `amount`, `discountable`, `tax_rates[]`, `discounts[]`. |
| `POST /v1/invoices/{id}/add_lines` | `lines[]`: ad-hoc (`amount`, or `unit_amount`+`quantity`, or `price`) or `invoice_item` to attach a pending item. Draft only. |
| `POST /v1/invoices/{id}/update_lines` | `lines[{id, ...update fields}]`. Draft only. |
| `POST /v1/invoices/{id}/remove_lines` | `lines[{id, behavior}]`, `behavior` = `delete` (default) or `unassign` (back to pending). Draft only. |
| `GET /v1/invoice_payments` | List settled invoice payments. Filters: `invoice`, `payment`, `status`, `created`. |
| `GET /v1/invoice_payments/{id}` | Retrieve. |
| `POST /v1/invoices/{id}/finalize` | Draft to open, numbers it, requests payment. Optional `auto_advance`. |
| `POST /v1/invoices/{id}/pay` | **Report a collected payment.** |
| `POST /v1/invoices/{id}/payment_failed` | **Report a failed charge attempt.** |
| `POST /v1/invoices/{id}/request_payment` | Re-emit `invoice.payment_requested` now (open `charge_automatically` invoices only); the grace and dunning schedule is unchanged. |
| `POST /v1/invoices/{id}/send` | Mark an open invoice as sent to the customer (`invoice.sent` event) so they can pay at the hosted link. |
| `POST /v1/invoices/{id}/void` | Void an open invoice. |
| `POST /v1/invoices/{id}/mark_uncollectible` | Give up collecting an open invoice; a `past_due` or `unpaid` subscription returns to `active` when nothing else is overdue, and the customer's `delinquent` flag is cleared. |
| `GET /v1/invoices/upcoming` | Preview the next invoice (query parameters). |
| `POST /v1/invoices/create_preview` | Same preview with a request body. |

Create/update fields: `customer`, `collection_method`, `auto_advance`, `currency`, `days_until_due` (1-3650),
`due_date`, `description`, `footer`, `statement_descriptor` (max 22), `custom_fields[{name,value}]` (max 4),
`default_tax_rates[]`, `discounts[]`, `effective_at`, `automatically_finalizes_at`, `number`, `metadata`;
create only: `subscription`, `pending_invoice_items_behavior` (`include|exclude`).

**Explaining an invoice.** Every line carries its period, quantity, `unit_amount`, `discount_amounts`,
`pretax_credit_amounts` and `taxes`. Metered lines (and the pending invoice item a removed metered item leaves) also
carry `usage`: `source` (`meter` or `usage_records`), `meter`, `aggregation`, `start`, `end`, `events` (how many were
counted), `value` (the raw aggregate), `quantity`, `billed_on_item` and `computed_at`. The events counted are those
timestamped in `[start, end)` that were received by `computed_at` and not cancelled at that time, so a later late or
cancelled event can be told apart from the billed usage. `calculation_version` on the invoice names the calculation
rules it was finalized with (null on drafts and on invoices finalized before versioning); the code bumps
`InvoiceCalculator::VERSION` whenever the same inputs would produce other amounts.

**Pay** body: `payment_reference` (your charge id, max 255), `amount` (minor units; defaults to the amount due,
a smaller amount is a partial payment), `paid_at` (unix), `paid_out_of_band` (boolean, payment happened outside the
merchant's usual flow). Marks the invoice `paid` and, for a subscription invoice, returns it to `active` when nothing
else is overdue. When the money came through a connected gateway, use the gateway payment's `provider_reference` as
`payment_reference`: a later webhook or reconciliation of that payment is then recognised as the same money and not
flagged `requires_refund`, and the payment stays open when the report pays the invoice (other open payments are
canceled) so its return or `billing:payments:reconcile` settles it. Report the whole amount the gateway collected: if
the gateway collected more than the reports under that reference (plus what a settling report credited to the
customer balance), the payment is flagged `requires_refund` for the difference
(`provider_details.over_collected_amount`).

**Payment failed** body: `failure_code`, `failure_message`. Counts as a failed attempt for dunning; it does not close
the invoice.

**Preview** parameters: `customer` or `subscription`, `currency`, `invoice_items[{amount, unit_amount, quantity, price, description, tax_rates[], period{start,end}}]`,
`subscription_details{items[{price, quantity}]}`, `discounts[]`. Nothing is stored and no event is emitted.

## Invoice items

Scopes: `invoiceitems`. Object `invoiceitem` (`ii_`). Pending items (no `invoice`) are collected by the next invoice.

| Method and path | Description |
|---|---|
| `GET /v1/invoiceitems` | List. Filters: `customer`, `invoice`, `pending` (boolean). Expand `data.customer`, `data.invoice`. |
| `POST /v1/invoiceitems` | Create: `customer` (required), plus `amount` or `price` or `unit_amount` + `quantity`, `currency`, `description`, `discountable`, `discounts`, `invoice`, `subscription`, `tax_rates[]`, `period{start,end}`, `metadata`. |
| `GET /v1/invoiceitems/{id}` | Retrieve. Expand `customer`, `invoice`. |
| `POST /v1/invoiceitems/{id}` | Update (proration items cannot be edited). |
| `DELETE /v1/invoiceitems/{id}` | Delete. |

## Credit notes

Scopes: `credit_notes`. Object `credit_note` (`cn_`). A credit note reduces an invoice. Because no money moves, the
refund side is a **reference** you record: credit the customer balance (`credit_amount`), record an out-of-band amount
(`out_of_band_amount`) or note a refund you made yourself (`refund_amount` with `refund_reference`).

| Method and path | Description |
|---|---|
| `GET /v1/credit_notes` | List. Filters: `invoice`, `customer`. Expand `data.customer`, `data.invoice`. |
| `GET /v1/credit_notes/preview` | Preview with the create parameters as query string. |
| `GET /v1/credit_notes/preview/lines` | Preview lines. |
| `POST /v1/credit_notes` | Create: `invoice` (required), `amount` or `lines[]`, `reason`, `memo`, `metadata`, `effective_at`, `credit_amount`, `refund_amount`, `refund_reference`, `refunds`, `out_of_band_amount`. |
| `GET /v1/credit_notes/{id}` | Retrieve. Expand `customer`, `invoice`. |
| `GET /v1/credit_notes/{id}/lines` | List lines. |
| `POST /v1/credit_notes/{id}` | Update `memo`, `metadata`. |
| `POST /v1/credit_notes/{id}/void` | Void; only allowed for a credit note that reduced the amount due of a still open invoice (`credit_note_not_voidable` otherwise). |

A credit note has two customer-facing links built from its unguessable token, with no `hosted_credit_note_url` field
(Stripe's credit note only has `pdf`): the page `{APP_URL}/cn/{token}` and the PDF in the `pdf` field
(`{APP_URL}/cn/{token}/pdf`). The page uses the same layout, security headers, language and Jalali dates as the hosted
invoice page, is not indexed, and does not expire. The credit note email and the hosted invoice page link to it.

On create, `refunds[]` takes Stripe's `{refund, amount_refunded}`: `refund` is the `re_` id (or the `reference`) of a
recorded refund of a succeeded payment of this invoice whose money reached the invoice, in its currency, `pending` or
`succeeded` (unknown, other account or mode: `400 resource_missing`; another invoice, a payment that never paid it or
another currency: `400 credit_note_refund_not_on_invoice`; failed or canceled: `400 credit_note_refund_not_creditable`).
The issued credit notes of the invoice together never claim more of one refund than its `amount`
(`400 credit_note_refund_exceeds_refund`); the refund rows are locked while the note is created, so concurrent notes
cannot both pass. `refund_reference` stays free text for a refund made outside billing, and is checked the same way
when it names a recorded refund. Preview applies the same checks.

`refunds[]` lists `{id, amount, status, reference}`; `reference` is the refund's `re_` id or reference you gave. When
that refund is reversed later (`failed` or `canceled` after it succeeded, or a named `pending` one ends `failed` or
`canceled`), the entry's `status` becomes `reversed` and
its amount moves to `credit_amount` as customer balance credit (`credit_note.updated`); `total`, `post_payment_amount`
and the invoice do not change. See [features/payment-gateways.md](features/payment-gateways.md#reversed-refunds-and-credit-notes).

## Subscriptions

Scopes: `subscriptions`. Object `subscription` (`sub_`). Status: `incomplete`, `incomplete_expired`, `trialing`,
`active`, `past_due`, `unpaid`, `canceled`, `paused`. Beyond Stripe: `dunning_policy` (create and update; empty to
unset) and `access_suspended_at` (read only, see [Billing settings](#billing-settings)).

| Method and path | Description |
|---|---|
| `GET /v1/subscriptions` | List (excludes ended ones unless `status=all|ended|<status>`). Filters: `customer`, `price`, `status`, `collection_method`, `current_period_start`, `current_period_end` (timestamp or operators). Expand `data.customer`, `data.latest_invoice`, `data.discounts`, `data.items.data.price.product`. |
| `POST /v1/subscriptions` | Create. |
| `GET /v1/subscriptions/{id}` | Retrieve (same expansions). |
| `POST /v1/subscriptions/{id}` | Update. |
| `DELETE /v1/subscriptions/{id}` | Cancel now: `invoice_now`, `prorate`, `cancellation_details{comment, feedback}`. |
| `POST /v1/subscriptions/{id}/resume` | Resume a paused subscription. `billing_cycle_anchor=now` (default): a new period starts now (anchor = now) and is invoiced at once, minus the pause credit, plus metered usage up to the pause. `unchanged`: the anchor stays and the stub to the next boundary is prorated (`proration_behavior=none` skips it). Frozen open invoices resume collection with their timeline shifted by the paused time; status `active` (or `past_due` if one is already overdue, `trialing` for a trial paused midway). |
| `DELETE /v1/subscriptions/{id}/discount` | Remove the subscription discount. |

Create: `customer` and `items[{price, quantity, metadata, tax_rates[]}]` (1-20) required, `collection_method`,
`days_until_due` (required for `send_invoice`), `payment_behavior` (`default_incomplete` default, `allow_incomplete`),
`proration_behavior` (`create_prorations|none|always_invoice`), `billing_cycle_anchor` (timestamp),
`billing_cycle_anchor_config{day_of_month (1-31, required), month (1-12, yearly prices only), hour, minute, second}` (UTC; monthly or yearly prices; exclusive with `billing_cycle_anchor` and `backdate_start_date`; the first full period starts at the next matching moment, a prorated stub covers the time before it, and days past the end of a month use its last day),
`backdate_start_date`, `cancel_at` (timestamp or `min_period_end|max_period_end`), `cancel_at_period_end`,
`trial_end` (timestamp or `now`), `trial_period_days`, `trial_settings{end_behavior{missing_payment_method}}`,
`default_tax_rates[]`, `description`, `coupon`, `promotion_code`, `discounts[]`, `add_invoice_items[{price, quantity}]`,
`pause_collection{behavior (keep_as_draft|mark_uncollectible|void), resumes_at}` (periods keep renewing; already-open invoices get no requests or dunning while set, and their timeline is shifted by the paused time when it ends), `metadata`.

Update takes the same fields except those that only apply on create, plus `proration_date`, `cancellation_details`,
and `items[{id, price, quantity, deleted, clear_usage, ...}]` (existing items are addressed by `id`;
`billing_cycle_anchor` is `now|unchanged`; `discounts[][discount]=di_...` keeps an existing discount, `items[][discounts][][discount]=di_...` one of that item;
on create an id is a 400). Subscriptions managed by a schedule only accept `metadata` and
`description` here.

**Activation.** With `default_incomplete` the subscription is `incomplete` until its first invoice is reported paid
(`POST /v1/invoices/{id}/pay` or a provider callback); unpaid after 23 hours it becomes `incomplete_expired` and the
invoice is voided. With `allow_incomplete` it is `active` immediately.
**Renewal.** At period end the renewal invoice is created and the subscription stays `active` through the grace window
(default 24h) while `invoice.payment_requested` is re-sent (default every 6h); unpaid after the grace window it goes
`past_due`, then dunning and the final action apply (all configurable under [Billing settings](#billing-settings)).

## Subscription items

Scopes: `subscription_items`. Object `subscription_item` (`si_`). Thin wrappers over a subscription update.

| Method and path | Description |
|---|---|
| `GET /v1/subscription_items` | List; `subscription` is required. Expand `data.price.product`. |
| `POST /v1/subscription_items` | Add: `subscription`, `price` (required), `quantity`, `metadata`, `tax_rates[]`, `proration_behavior`, `proration_date`, `payment_behavior`. |
| `GET /v1/subscription_items/{id}` | Retrieve. Expand `price.product`. |
| `POST /v1/subscription_items/{id}` | Update `price`, `quantity`, `metadata`, `tax_rates[]`, `clear_usage`, proration parameters. |
| `DELETE /v1/subscription_items/{id}` | Remove the item (proration parameters accepted). |

## Usage records

Legacy usage reporting for metered items that are **not** billed from a meter (a meter-based item answers 400 and
must use [meter events](#meter-events)).

| Method and path | Description |
|---|---|
| `POST /v1/subscription_items/{id}/usage_records` | `quantity` (required), `timestamp` (unix or `now`, inside the current period), `action` (`increment` adds to the usage at that timestamp, `set` replaces it). The period total follows the price's `aggregate_usage`: `sum` of the timestamps, their `max`, the latest in the period (`last_during_period`) or the latest ever (`last_ever`, carried into later periods). Scope `subscription_items` write. |
| `GET /v1/subscription_items/{id}/usage_record_summaries` | One `usage_record_summary` per period, newest first (open period first, `invoice: null`). Pagination. Scope `subscription_items` read. |

## Subscription schedules

Scopes: `subscription_schedules`. Object `subscription_schedule` (`sub_sched_`). A schedule drives a subscription
through phases; the engine performs the transitions.

| Method and path | Description |
|---|---|
| `GET /v1/subscription_schedules` | List. Filters: `customer`, `scheduled` (boolean), `canceled_at`, `completed_at`, `released_at`. Expand `data.customer`, `data.subscription`. |
| `POST /v1/subscription_schedules` | Create: `customer` (or `from_subscription`), `start_date`, `end_behavior` (`release|cancel`), `phases[]`, `default_settings`, `metadata`. |
| `GET /v1/subscription_schedules/{id}` | Retrieve. Expand `customer`, `subscription`. |
| `POST /v1/subscription_schedules/{id}` | Update `phases`, `end_behavior`, `default_settings`, `metadata`, `proration_behavior`. The current phase's `start_date` cannot change. |
| `POST /v1/subscription_schedules/{id}/release` | Detach the subscription and keep it running. |
| `POST /v1/subscription_schedules/{id}/cancel` | Cancel the schedule and its subscription. |

Phase fields: `start_date`, `end_date` or `iterations` or `duration{interval, interval_count}`,
`items[{price, quantity, metadata, tax_rates[], discounts[]}]`, `discounts[]`, `add_invoice_items[{price, quantity}]`,
`billing_cycle_anchor`, `collection_method`, `default_payment_method`, `default_tax_rates[]`, `description`,
`invoice_settings{days_until_due}`, `metadata`, `proration_behavior`, `trial_end`.
`default_settings` accepts `billing_cycle_anchor`, `collection_method`, `default_payment_method`, `description`,
`invoice_settings{days_until_due}`.

## Billing meters

Scopes: `billing_meters`. Object `billing.meter` (`mtr_`). Usage-based billing: ingest [meter events](#meter-events),
bill them through a metered price whose `recurring[meter]` points at the meter.

| Method and path | Description |
|---|---|
| `GET /v1/billing/meters` | List. Filter `status` (`active|inactive`). |
| `POST /v1/billing/meters` | Create: `display_name`, `event_name`, `default_aggregation{formula: sum|count|last}` (required), `customer_mapping{type: by_id, event_payload_key}`, `value_settings{event_payload_key}`, `event_time_window` (`day|hour`). |
| `GET /v1/billing/meters/{id}` | Retrieve. |
| `POST /v1/billing/meters/{id}` | Update `display_name`. |
| `POST /v1/billing/meters/{id}/deactivate` | Stop accepting events. |
| `POST /v1/billing/meters/{id}/reactivate` | Accept events again. |
| `GET /v1/billing/meters/{id}/event_summaries` | See [Meter event summaries](#meter-event-summaries). |

## Meter events

Scope: `billing_meter_events` (write).

| Method and path | Description |
|---|---|
| `POST /v1/billing/meter_events` | Record usage: `event_name` (required, matches a meter), `payload` (required; string values, includes the customer id under the meter's `customer_mapping` key and the value under `value_settings`), `identifier` (idempotency key per event, max 100), `timestamp` (unix, defaults to now). |
| `POST /v1/billing/meter_event_adjustments` | Cancel a recorded event: `event_name`, `type=cancel`, `cancel[identifier]`. |

## Usage corrections

Not in Stripe. Scope: `billing_meters` (read). When an event arrives or is cancelled after the invoice that billed its
window was finalized, `billing:usage:reconcile` records the difference as a `billing.usage_correction` and, with the
billing setting `late_usage=invoice_next` (default), adds it to the customer's next invoice as a pending item
(`status=invoiced`, `invoice_item`); with `late_usage=record` it is only recorded (`status=recorded`).

| Method and path | Description |
|---|---|
| `GET /v1/billing/usage_corrections` | List, newest first. Filters: `customer`, `invoice`, `status` (`invoiced` or `recorded`). |
| `GET /v1/billing/usage_corrections/{id}` | Retrieve: `invoice`, `invoice_line_item`, `meter`, `period`, `quantity_before`, `quantity_after`, `amount`. |

## Meter event summaries

`GET /v1/billing/meters/{id}/event_summaries` (scope `billing_meters` read): `customer` (required),
`start_time`, `end_time` (required, aligned to the minute), `value_grouping_window` (`hour|day`, optional),
plus the usual list cursors. Returns aggregated values per window.

## Payments and refunds

Scopes: `payments`. Object `payment` (`pay_`), `refund` (`re_`). Payments exist for collection through a payment
gateway (hosted invoice, Checkout, portal, `POST /v1/payments`, off-session renewals) and are settled only after the
gateway confirms them server-to-server (return verification or signed webhook). `payment_gateway` is the connection
(`pgw_`), null for the platform provider; `provider` is the driver key.
Status: `pending`, `requires_action`, `succeeded`, `failed`, `canceled`.
`failure_code` carries the gateway's decline code, `amount_mismatch` (the gateway reported another amount: the
invoice is not paid; `payment.requires_refund` follows when the driver did not refund it) or `abandoned` (a
connection payment still open 48 hours after it started, canceled by `billing:payments:reconcile`; money that arrives
later still pays the invoice). `provider_details` (object, read-only) holds gateway values kept for reconciliation:
SEP `ref_num`, `trace_no`, `rrn`, `reported_amount` / `reported_currency` of a refused mismatch, and
`over_collected_amount` (what the gateway collected beyond the merchant's report of this payment under its
`provider_reference`).
`requires_refund_at` (unix time or null) is set with `payment.requires_refund` (a refused mismatch, money collected
for an invoice that was already paid or void, unless the merchant already reported it there under the payment's
`provider_reference`, or the part of it beyond such a report) and cleared once that money is refunded
(`refunded_amount` reaches what the gateway collected, or `over_collected_amount`); a refund of it that the gateway
later fails or cancels sets it again.
A refund's `issued_via` (not a Stripe field) says who made it: `gateway` (issued through the payment's connection by
`POST /v1/payments/{id}/refunds` without `reference`), `mirrored` (made at the gateway and recorded from its webhook,
also one you recorded under the gateway's refund id once the webhook reports it) or `recorded` (recorded by you).
Connection payments left `requires_action` or `pending` (a verify that timed out, a customer who never came back) are
re-checked with the gateway every 10 minutes by `billing:payments:reconcile`; see
[features/payment-gateways.md](features/payment-gateways.md#reconciliation-billingpaymentsreconcile).

| Method and path | Description |
|---|---|
| `GET /v1/payments` | List. Filters: `invoice`, `customer`, `provider`, `payment_gateway`, `status`, `requires_refund` (`true`/`false`). Expand `data.invoice`, `data.customer`. |
| `POST /v1/payments` | Start a payment for an open invoice: `invoice` (required), `payment_gateway` (defaults to the default or only active connection that collects the currency and amount), `provider` (an explicit platform provider), `return_url` (https only in live mode), `metadata`. The response carries `redirect_url` for the customer (a hosted auto-submitting form for gateways that need a POST). No gateway able to collect, several without a default, or an unusable `payment_gateway`: `400 payment_gateway_unavailable`. |
| `GET /v1/payments/{id}` | Retrieve. Expand `invoice`, `customer`. |
| `GET /v1/payments/{id}/refunds` | List refunds. |
| `POST /v1/payments/{id}/refunds` | **Record** a refund you issued: `reference`, `amount` (defaults to the remainder), `status` (`pending|succeeded`), `reason` (`duplicate|fraudulent|requested_by_customer|other`), `metadata`. Without `reference` the refund is **issued** through the payment's gateway when it has the `refunds` capability (else 400); a gateway refusal is `400 gateway_refund_failed`. Refunds made in the Stripe or PayPal dashboard are recorded from their webhooks under the gateway refund id; record such a refund by hand only with that id as `reference`. Refundable payments: `succeeded` ones, and `failed` ones with `failure_code` `amount_mismatch` whose money was kept (`provider_details.reported_amount`): those refund up to the reported amount, in `reported_currency` (the refund's `currency`). |
| `GET /v1/payments/{id}/refunds/{re}` | Retrieve. |
| `POST /v1/payments/{id}/refunds/{re}` | Update the `status` of a `pending` refund (`succeeded|failed|canceled`), or report that a `succeeded` one bounced (`failed|canceled`): it is reversed, `refunded_amount` and the refundable amount get the money back, `requires_refund_at` is set again when billing never kept that payment, and an issued credit note naming the refund turns that share into customer balance credit. Refunds with `issued_via` `gateway` or `mirrored` of a connection with the `refund_webhooks` capability (Stripe, PayPal) change only from the gateway's webhooks, pending ones too: `400 refund_managed_by_gateway`; refunds you recorded on such a connection (`recorded`) are yours to settle or reverse. A `failed` or `canceled` refund answers 409; repeating the same status changes nothing. Sends `refund.updated` (and `refund.failed`). |

## Payment gateways

Scopes: `payment_gateways`. Object `payment_gateway` (`pgw_`): this account's own connection to an installed gateway
driver, per mode (test-mode connections use the gateway sandbox). Guide: [features/payment-gateways.md](features/payment-gateways.md).

| Method and path | Description |
|---|---|
| `GET /v1/payment_gateways/drivers` | The installed drivers: `id`, `label`, `credentials[{name, label, secret, required, help}]`, `currencies` (null = any), `minimum_amounts`, `capabilities` (`redirect`, `return_verify`, `webhook`, `off_session`, `refunds`, `refund_webhooks`: refunds made at the gateway are mirrored from its webhooks and only it changes their status; `webhook_registration`: the connection creates its own webhook at the gateway; `setup`: it can open a page where the customer saves a payment method, `mode=setup` checkout sessions). |
| `GET /v1/payment_gateways` | List. |
| `POST /v1/payment_gateways` | Connect: `driver` (required), `credentials{...}` (the driver's fields), `name`, `active`, `is_default` (clears the other defaults, each emitting `payment_gateway.updated` with `previous_attributes.is_default`), `currencies` (subset of the driver's), `metadata`. With `webhook_registration` drivers (Stripe, PayPal) and the webhook credential (`webhook_secret`, `webhook_id`) left empty, the webhook is created at the gateway and its credential stored; the outcome is in `webhook_registration`, and a failure does not fail the request. |
| `GET /v1/payment_gateways/{id}` | Retrieve. |
| `POST /v1/payment_gateways/{id}` | Update the same fields except `driver`; `credentials` merge (an empty value removes one, required ones must stay). On a connection with a registration, new credentials register the webhook again (the old endpoint is deleted with the old ones); a webhook credential typed by hand makes it manual and deletes the platform's endpoint. |
| `POST /v1/payment_gateways/{id}/register_webhook` | Create (or replace) the connection's webhook at the gateway with its credentials. `400 webhook_registration_failed` with the reason (also stored in `webhook_registration.error`); `400 payment_gateway_unsupported` for drivers without `webhook_registration`; 409 while another registration of it runs. Needs a public https webhook URL. |
| `DELETE /v1/payment_gateways/{id}` | Delete, with the webhook the platform registered for it. 409 while a payment is pending or a redirect is younger than 24 hours. Deleting the default makes the only other active connection of the mode the default (`payment_gateway.updated`, `previous_attributes.is_default` false); with several left, none is. |

Credentials are encrypted and write-only: responses carry `credentials` hints (`••••1234` for secret fields, the value
for non-secret ones), events `payment_gateway.created|updated|deleted` carry none. `webhook_url` is the URL to register
at the gateway; `webhook_registration` is `null` (manual) or `{status: registered|failed, endpoint, error, updated}`;
`return_url` is the prefix of the per-payment return URLs.

## Account

Scope: `account` (read). `GET /v1/account` returns the authenticated merchant account (`object` `account`, id `acct_...`):
`name`, `email` (support email), `country` (ISO code, set in Dashboard > Settings > Account, otherwise `null`),
`default_currency`, `settings` (`locale`, `timezone`, `persian_digits`, `irr_display`, `branding`), `live_mode`
(`enabled`, `requested_at`, `approved_at`: the platform's approval), `suspended`, `suspended_at`, `created`. It is the
same in test and live mode and has no secrets, keys, MFA settings or operator notes (the suspension reason is not
included). There is no write endpoint; the dashboard owner edits the settings. A suspended account gets `403
account_suspended` here like on every other call, so the suspension is visible to integrations through the error and the
`account.updated` webhook ([webhooks.md](webhooks.md)).

`settings.branding` follows Stripe's shape: `icon`, `logo`, `primary_color`, `secondary_color` (`#rrggbb` or `null`).
Stripe gives `icon` and `logo` as file ids; there is no Files API here, so they are the images' public URLs
(`/branding/<random name>.png|jpg`) or `null`. Branding is set in the dashboard only (Settings > Account > Branding), and a
change emits `account.updated`. See [features/branding.md](features/branding.md).

## Billing settings

Scope: `billing_settings`. One settings object per account and mode.

| Method and path | Description |
|---|---|
| `GET /v1/billing_settings` | Retrieve. |
| `POST /v1/billing_settings` | Update any of the fields below. |

| Field | Default | Rules |
|---|---|---|
| `renewal_grace_hours` | 24 | 0-168; hours a renewal invoice may stay unpaid before `past_due` |
| `payment_request_interval_hours` | 6 | 1-48; how often `invoice.payment_requested` is re-sent |
| `dunning_retry_days` | `[1,3,5,7]` | up to 8 strictly ascending days (1-60) after the grace window |
| `dunning_max_days` | 14 | 1-90, not below the last retry day |
| `final_action` | `cancel` | `cancel`, `unpaid`, `keep_past_due` |
| `mark_uncollectible` | false | also mark the invoice `uncollectible` at the final action |
| `access_cutoff_days` | null | 0-90, below `dunning_max_days`; days after dunning starts when a `past_due` subscription loses its entitlements (`access_suspended_at`) while requests continue; null = never |
| `incomplete_expiry_hours` | 23 | 1-72 |
| `invoice_prefix` | null | up to 12 characters, letters, digits, dashes; null numbers invoices `INV-000001`, ... |
| `customer_emails` | on, except `invoice.payment_requested` null and the opt-in `invoice.upcoming`, `payment_method.card_expiring`, `refund.succeeded` false | map of `invoice.finalized`, `invoice.payment_requested`, `invoice.payment_failed`, `invoice.paid`, `credit_note.created`, `customer.subscription.trial_will_end`, `customer.subscription.deleted`, `invoice.upcoming` (renewal reminder), `payment_method.card_expiring` (expiring card), `refund.succeeded` (refund receipt) to a boolean; for payment requests null = only `send_invoice` invoices, true = all, false = never. See README "Customer emails" |
| `renewal_reminder_days` | 7 | 3, 7, 15 or 30; days before a renewal the `invoice.upcoming` customer email goes out |

### Dunning policies

Not in Stripe. Scope: `billing_settings`. Object `billing.dunning_policy` (`dunp_`): `name`, `metadata` and the
collection fields above (`renewal_grace_hours`, `payment_request_interval_hours`, `dunning_retry_days`,
`dunning_max_days`, `final_action`, `mark_uncollectible`, `access_cutoff_days`), validated with the same rules. Fields
left out on create take the account settings. Assign one with `dunning_policy` on a subscription or a customer;
precedence is subscription, customer, account settings. Events: `billing.dunning_policy.created`, `.updated`, `.deleted`.

| Method and path | Description |
|---|---|
| `GET /v1/billing/dunning_policies` | List, newest first. |
| `POST /v1/billing/dunning_policies` | Create (`name` required). |
| `GET /v1/billing/dunning_policies/{id}` | Retrieve. |
| `POST /v1/billing/dunning_policies/{id}` | Update. Invoices in collection keep their grace end and dunning start; later steps follow the new values. |
| `DELETE /v1/billing/dunning_policies/{id}` | Delete; 409 while a customer or subscription uses it. |

## Events

Scope: `events`. Object `event` (`evt_`); events are kept for 30 days. The full catalog is in
[webhooks.md](webhooks.md) and [PLAN.md](PLAN.md).

| Method and path | Description |
|---|---|
| `GET /v1/events` | List. Filters: `type` (exact or `family.*`), `types[]` (max 20, exclusive with `type`), `delivery_success` (boolean), `created`. |
| `GET /v1/events/{id}` | Retrieve. |
| `POST /v1/events/{id}/resend` | Resend to one endpoint: `webhook_endpoint` (required), up to 30 days after the event. Scope `webhook_endpoints` write. |

## Webhook endpoints and deliveries

Scopes: `webhook_endpoints`. Objects `webhook_endpoint` (`we_`), `webhook_delivery` (`whd_`). Signing, headers and
verification code: [webhooks.md](webhooks.md).

| Method and path | Description |
|---|---|
| `GET /v1/webhook_endpoints` | List. |
| `POST /v1/webhook_endpoints` | Create: `url`, `enabled_events[]` (required; exact types, `family.*` or `*`), `description`, `metadata`, `api_version` (only the current version, `2026-10-30`, is accepted; returned on the object, `null` when not given, not updatable). The `secret` (`whsec_...`) is returned **only** here, on `rotate_secret` and when the URL changes. Live: https, public host. Max 16 per account and mode. |
| `GET /v1/webhook_endpoints/{id}` | Retrieve. |
| `POST /v1/webhook_endpoints/{id}` | Update `url`, `enabled_events`, `description`, `metadata`, `disabled`. Changing the URL generates a new secret. `disabled=false` also ends a failing streak (see failure notices in [webhooks.md](webhooks.md#retries-and-automatic-disabling)). |
| `DELETE /v1/webhook_endpoints/{id}` | Delete. |
| `POST /v1/webhook_endpoints/{id}/rotate_secret` | New secret; `expire_current_secret_in_hours` (0-24, default 24) keeps the old one valid, both signatures are sent meanwhile. |
| `POST /v1/webhook_endpoints/{id}/test` | Send a `test.webhook` event to this endpoint only. |
| `GET /v1/webhook_endpoints/{id}/deliveries` | List deliveries. Filters: `status`, `event`. Expand `data.attempts`. |
| `GET /v1/webhook_deliveries/{id}` | Retrieve a delivery. Expand `attempts`. |
| `POST /v1/webhook_deliveries/{id}/resend` | Resend that delivery. |

## Test clocks

Scopes: `test_clocks`. Object `test_helpers.test_clock` (`clock_`). **Test mode only**; live keys get
`400 test_clock_livemode_not_allowed`.

| Method and path | Description |
|---|---|
| `GET /v1/test_helpers/test_clocks` | List. |
| `POST /v1/test_helpers/test_clocks` | Create: `frozen_time` (unix, required), `name`. |
| `GET /v1/test_helpers/test_clocks/{id}` | Retrieve. |
| `POST /v1/test_helpers/test_clocks/{id}/advance` | Move `frozen_time` forward (`frozen_time` is required) and replay the billing engine synchronously for the attached customers, due moment by due moment; the clock's `status` is `advancing` meanwhile and `ready` afterwards, and `test_helpers.test_clock.advanced` is emitted. |
| `DELETE /v1/test_helpers/test_clocks/{id}` | Delete the clock and the customers attached to it. |

Attach a clock with `test_clock` on `POST /v1/customers`.

## Payment methods

Scopes: `payment_methods`. Object `payment_method` (`pm_`): a gateway token (Stripe `pm_...`, a PayPal vault id, a bank
mandate) with display details, never a card number or CVC. Endpoints, attach/detach and defaults:
[features/payment-methods.md](features/payment-methods.md). Fields that are not Stripe's: `provider`, `payment_gateway`
(the connection, `pgw_...`, whose token it is; off-session charges go through it), `provider_reference` (the token) and
`origin`: `checkout` (saved with a payment the customer agreed to save it for), `setup` (a `mode=setup` checkout session
or a SetupIntent), `gateway` (added at the gateway, e.g. the Stripe dashboard or Elements on your site, and mirrored
from its signed webhook) or `api` (`POST /v1/payment_methods`). Methods added at Stripe or PayPal are mirrored on the
customer the connection maps them to; see [the guide](features/payment-methods.md#methods-added-at-the-gateway).

## Checkout sessions

Scopes: `checkout_sessions`. Object `checkout.session` (`cs_`). A hosted page (`/c/pay/{token}`) that collects customer
details and starts a subscription or payment through the payment provider (`mode=subscription` or `mode=payment`), or,
with `mode=setup`, the gateway's own page where the customer saves a card for later.

| Method and path | Description |
|---|---|
| `GET /v1/checkout/sessions` | List. Filters: `customer`, `subscription`, `status` (`open|complete|expired`), `payment_status` (`paid|unpaid|no_payment_required`), `client_reference_id`. Expand `data.line_items`, `data.customer`, `data.subscription`, `data.invoice`. |
| `POST /v1/checkout/sessions` | Create (response includes the hosted `url`). `mode=setup`: see below. |
| `GET /v1/checkout/sessions/{id}` | Retrieve. |
| `GET /v1/checkout/sessions/{id}/line_items` | List line items. Expand `data.price`. |
| `POST /v1/checkout/sessions/{id}/expire` | Expire an open session. |

Create: `mode` (required), `line_items[{price, quantity, adjustable_quantity{enabled, minimum, maximum}, tax_rates[]}]` (required),
`success_url` (required), `cancel_url`, `customer` or `customer_email`, `client_reference_id`, `allow_promotion_codes`,
`discounts[{coupon|promotion_code}]` (max 1), `subscription_data{trial_period_days, trial_end, trial_settings, metadata, description, billing_cycle_anchor, proration_behavior}`,
`payment_method_collection`, `billing_address_collection`, `custom_text{submit, after_submit, shipping_address, terms_of_service_acceptance}{message}`, `phone_number_collection{enabled}`,
`shipping_address_collection{allowed_countries[]}`, `consent_collection{terms_of_service}`, `expires_at`, `locale`, `metadata`.
An open session's `amount_total`, `total_details.amount_tax` and line item amounts include the tax completion will charge: the
items' `tax_rates` (same math as invoices), or with `automatic_tax[enabled]` the estimate when the customer already has a tax
location; the final tax is recomputed at completion.
`shipping_address_collection` shows required shipping fields limited to those countries (ISO 3166-1, stored uppercase); the
session then has `shipping_details{name, address}` (also under `collected_information`) and a customer the checkout creates gets
it as `shipping`. `consent_collection[terms_of_service]=required` shows a required checkbox (the account's terms of service URL
from Settings > Account, or the `custom_text[terms_of_service_acceptance]` text; one of them is required) and records
`consent{terms_of_service: "accepted"}`. `custom_text[shipping_address]` needs shipping collection and
`custom_text[terms_of_service_acceptance]` needs required consent (`400`). `consent_collection[promotions]` and
`[payment_method_reuse_agreement]` answer `400 parameter_unsupported`.
Lapsed sessions are expired by `billing:checkout:expire`.

`mode=setup` (as Stripe's, nothing is charged) takes only `customer` (required), `success_url` (required), `cancel_url`,
`payment_gateway` (not a Stripe parameter), `currency`, `client_reference_id`, `metadata` and `expires_at`; anything else,
`line_items` and card fields included, is `400 parameter_unknown`. It opens Stripe Checkout in setup mode on a connection
with the `setup` capability: `payment_gateway`, else the connection that already knows the customer, else the one of
their default payment method, else the default or only one (`400 payment_gateway_unavailable` when none can; a refusal by
Stripe is `400 payment_gateway_error` and leaves the session `expired`). `url` is the Stripe page; `payment_status` is
`no_payment_required`; `payment_gateway` is the connection. The customer returns through `/c/setup/{token}`, which
asks Stripe whether the session saved a card and then redirects to `success_url` (`{CHECKOUT_SESSION_ID}` is replaced) or,
when nothing was saved, to `cancel_url`. The return and Stripe's signed webhooks (`checkout.session.completed`,
`setup_intent.succeeded`) attach the card to `customer` once (`origin` `setup`, the customer's default when they have
none), complete the session with `payment_method` (expandable, not a Stripe field) and send `payment_method.attached`
and `checkout.session.completed`. The customer portal's "Add a card" opens the same session.
A session with something to pay now needs a payment gateway that collects its currency, else creation answers
`400 payment_gateway_unavailable` (a trial session with nothing due is allowed). With several gateways the hosted page
lets the customer choose. Payment links follow the same rule at creation (links with a trial are allowed) and on an
update that removes the trial, changes the currency or activates the link again.

Payment links (`/v1/payment_links`, scopes `payment_links:read|write`, see [the feature doc](features/payment-links.md)) also take
`restrictions[completed_sessions][limit]` (read-only `count`; the link stops after that many completed sessions and shows
its inactive page, `410` for sessions still open), `inactive_message` (500 characters), `custom_text{submit, after_submit,
shipping_address, terms_of_service_acceptance}{message}` (1200 characters, rendered escaped), `phone_number_collection[enabled]`
(stored in `customer_details.phone`), `shipping_address_collection` and `consent_collection` (as on sessions, copied to every
session the link opens) and `line_items[][tax_rates]` (up to 5 ids per item, not with `automatic_tax`; shown on the line items;
updatable by item `id`). An empty string unsets `inactive_message`, a custom text part, the limit, `shipping_address_collection`,
`consent_collection` or an item's `tax_rates` on update.

Pricing tables have only `GET /v1/pricing_tables/{id}` (as in Stripe, they are built in the dashboard): the object adds
`appearance{primary_color, background_color}` and per price `button_text` and `trial_period_days`.
## Customer portal

Scopes: `billing_portal`. A hosted self-service area (`/p/{token}`, then `/portal`): invoice history, pay an open
invoice, cancel, switch price, according to a configuration.

| Method and path | Description |
|---|---|
| `GET /v1/billing_portal/configurations` | List. Filters: `active`, `is_default`. |
| `POST /v1/billing_portal/configurations` | Create: `name`, `active`, `default_return_url`, `business_profile{headline, privacy_policy_url, terms_of_service_url}`, `features{customer_update, invoice_history, payment_method_update, subscription_cancel{mode, proration_behavior, cancellation_reason}, subscription_update{default_allowed_updates, products[{product, prices[], adjustable_quantity}], proration_behavior, billing_cycle_anchor, schedule_at_period_end, trial_update_behavior}, subscription_pause}`, `metadata`. |
| `GET /v1/billing_portal/configurations/{id}` | Retrieve. |
| `POST /v1/billing_portal/configurations/{id}` | Update (same fields). |
| `POST /v1/billing_portal/sessions` | Create a session: `customer` (required), `configuration`, `return_url`, `locale`, `flow_data{type, after_completion, subscription_cancel{subscription}, subscription_update{subscription}, subscription_update_confirm{subscription, items[1]{id, price?, quantity?}, discounts[]{coupon|promotion_code}}, customer_update}`. Returns the one-time portal `url`. Expand `configuration`. |

## Inbound payment callbacks

`POST /webhooks/payments/{provider}` (the env-configured platform providers `external` and `fake`; merchant
connections use [their own URL](#inbound-gateway-calls)). **Unauthenticated by key**; each call is
verified before any data is touched, and is limited to 600 requests per minute per IP.

Headers: `X-Timestamp` (unix seconds, within 300 seconds of server time) and
`X-Signature: hex(hmac_sha256("<X-Timestamp>.<raw body>", secret))`, where `secret` is the provider's webhook secret
(`BILLING_EXTERNAL_PAYMENT_WEBHOOK_SECRET`, test mode has its own; several comma separated secrets allow rotation).
An optional IP allowlist (`BILLING_EXTERNAL_PAYMENT_ALLOWED_IPS`) is enforced first. The secret decides the mode, so a
test-mode secret can only settle test payments.

```json
{"callback_id": "cb_123", "payment_id": "pay_...", "reference": "gateway-ref",
 "status": "succeeded", "amount": 1000, "currency": "usd",
 "failure_code": null, "failure_message": null}
```

`status` is `succeeded|failed|canceled|requires_action`; `payment_id` or `reference` identifies the payment.
`amount`, when sent, must be an integer in the smallest currency unit (a string or decimal is rejected with 400).
A processed `callback_id` (or, when absent, a hash of timestamp and body) can never be applied twice: the replay gets
`409 callback_replayed`. Success returns `{"received": true}`; the invoice is marked paid and a
`payment.succeeded` / `payment.failed` event is recorded.

## Inbound gateway calls

- `POST /webhooks/gateways/{pgw_id}`: a connection's webhook (600 per minute per IP). The driver authenticates it with
  that connection's credentials (for example Stripe-Signature, PayPal verify-webhook-signature) before any data is
  touched; a bad signature is `401 invalid_signature`. Replays (same gateway event id) and events about payments that
  are not this connection's answer `200 {"received": true, "ignored": true}` and change nothing.
- `GET|POST /pay/return/{token}`: the customer coming back from the gateway (60 per minute per IP; no session, no
  CSRF, so a bank's cross-site POST works). `token` is single-purpose and stored on the payment. The driver verifies
  the outcome server-to-server; the browser's query or form values are never trusted. Then a redirect to the page that
  started the payment with `?payment=pay_...&payment_status=...`, or a small result page.
- `GET /pay/redirect/{pay_id}?signature=...`: signed hosted page that auto-submits the POST form some gateways need.
- `GET /c/setup/{token}`: the customer coming back from a `mode=setup` checkout session (60 per minute per IP). The driver
  asks the gateway whether a method was saved; the browser's query is never trusted.
- Saved-method events (Stripe `payment_method.*`, `setup_intent.succeeded`, `checkout.session.completed` of a setup session,
  `customer.deleted`; PayPal `VAULT.PAYMENT-TOKEN.CREATED|DELETED`) arrive at the connection's webhook URL as well: the
  object is re-fetched from the gateway and mirrored on the mapped customer, once per gateway event id. One for a
  customer the connection does not know answers `ignored`.

## Restricted key scopes

A restricted key (`rk_...`) carries a map of resource to `read` or `write` (`write` includes `read`; `*` is a
wildcard default). Any route that declares no scope is closed to restricted keys. Secret keys pass every check.

| Scope | Covers |
|---|---|
| `customers` | customers, balance transactions, customer discount |
| `products`, `prices`, `tax_rates` | catalog |
| `coupons`, `promotion_codes` | discounts |
| `invoices`, `invoiceitems`, `credit_notes` | invoicing, payment reporting (`pay`, `payment_failed`) is `invoices` write |
| `subscriptions`, `subscription_items`, `subscription_schedules` | subscriptions (usage records need `subscription_items` write) |
| `billing_meters`, `billing_meter_events` | usage-based billing (`billing_meter_events` is write-only) |
| `payments` | payments, refunds |
| `payment_gateways` | payment gateway connections and the driver list |
| `billing_settings` | renewal and dunning settings |
| `account` | the account resource (read only) |
| `events` | events (resend needs `webhook_endpoints` write) |
| `webhook_endpoints` | endpoints, deliveries, rotate, test, resend |
| `test_clocks` | test clocks (test mode only) |
| `checkout_sessions`, `billing_portal` | Checkout and the customer portal |
