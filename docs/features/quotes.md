# Quotes

A quote is a priced proposal for a customer: line items (recurring and one-time), discounts, terms. The customer reads
it on a hosted page (or a PDF) and accepts it; accepting creates the subscription and/or the invoice. Modeled on
Stripe's Quotes API. Nothing is billed, redeemed or invoiced until a quote is accepted, and no money ever moves here
(collection works as for any invoice: `invoice.payment_requested` for `charge_automatically`, the hosted invoice for
`send_invoice`).

Scopes: `quotes` (restricted keys; `write` includes `read`). Object `quote` (`qt_`), line items `li_`.

## Lifecycle

| Status | Meaning |
|---|---|
| `draft` | Editable (`POST /v1/quotes/{id}`), no number, no customer link. |
| `open` | Finalized: numbered `QT-<invoice prefix>-0001-1` (the last part is the revision), priced again, hosted link live. Not editable. |
| `accepted` | Accepted by the customer (hosted page) or through the API; `subscription` / `invoice` are set. |
| `canceled` | Canceled by the merchant, replaced by a revision, or **expired**: a draft or open quote past `expires_at` is canceled (Stripe has no separate expired status). |

`expires_at` defaults to 30 days after creation and may be at most a year ahead. It can be set on create, update and
finalize. Draft and open quotes past it are canceled: by the engine step (`billing:advance`), and on the spot when a
lapsed quote is read, updated, finalized or accepted (those writes answer `400 quote_expired`). A quote of a test clock
customer is judged on the clock's time, in the API, the dashboard and the hosted page.

## API

| Method and path | Description |
|---|---|
| `POST /v1/quotes` | Create a draft. |
| `GET /v1/quotes` | List. Filters: `customer`, `status`. Expand `data.line_items`, `data.customer`, `data.subscription`, `data.invoice`. |
| `GET /v1/quotes/{id}` | Retrieve. Same expansions without `data.`. |
| `POST /v1/quotes/{id}` | Update a draft (`400 quote_not_draft` otherwise). `line_items` and `discounts` replace the current ones, `metadata` and `subscription_data.metadata` merge. |
| `POST /v1/quotes/{id}/finalize` | Open the quote and lock its terms (see Locked terms). Optional `expires_at`. Prices are recomputed, so a coupon that lapsed or a price that was archived since the draft fails here; with `automatic_tax` the customer needs a tax location (`400 customer_tax_location_invalid`). |
| `POST /v1/quotes/{id}/accept` | Accept (open quotes only, `400 quote_not_open`; a lapsed one is canceled and answers `400 quote_expired`). |
| `POST /v1/quotes/{id}/cancel` | Cancel a draft or open quote. |
| `GET /v1/quotes/{id}/line_items` | The line items (expand `data.price`). |
| `GET /v1/quotes/{id}/computed_upfront_line_items` | The lines of the first invoice (see Totals). |
| `GET /v1/quotes/{id}/pdf` | The PDF (`application/pdf`), finalized quotes only (`400 quote_not_finalized`). The same renderer as the hosted page. |

Create fields: `customer` (required), `line_items[{price | price_data, quantity}]` (required, at most 20 recurring and 20
one-time lines), `discounts[{coupon | promotion_code}]` (up to 5), `collection_method` (`charge_automatically` default,
`send_invoice`), `days_until_due` or `invoice_settings[days_until_due]` (send_invoice only),
`subscription_data[{description, trial_period_days, effective_date, metadata}]`, `automatic_tax[enabled]`, `header`, `description`, `footer`,
`expires_at`, `metadata`, `from_quote[{quote, is_revision}]`.

`price_data` is `{currency, product, unit_amount | unit_amount_decimal, recurring{interval, interval_count}, tax_behavior}`
with `product` an existing product id. It creates a throwaway **inactive** price (it is never in the price list, but a
`price.created` event is recorded for it); it is activated for the instant of acceptance, because the subscription and
invoice services only take active prices, and deactivated again.

Line rules are the same as for a Checkout Session: one currency (and the customer's), recurring prices share one
interval, a recurring price appears once, metered prices take no quantity.

## Totals

- `amount_subtotal`, `amount_total`, `total_details` cover all lines, one period of each recurring item, with the
  discounts and the customer's default tax rates applied (the same calculator as invoices).
- `computed.upfront` is what the first invoice bills: like the above, except recurring lines count as zero while a trial
  (`trial_period_days`) or a future `effective_date` defers them. Its lines are `computed_upfront_line_items`.
- `computed.recurring` is what each later period bills (`null` without recurring lines), with `interval` and
  `interval_count`; a `once` coupon is not applied to it.
- Tax: the customer's default tax rates, or with `automatic_tax[enabled]=true` the automatic tax result (rate per price from the
  customer's location, the merchant's registrations and rules, and the price or account `tax_behavior`; `automatic_tax.status` as
  on invoices). A tax exempt customer pays none.
- Discounts are in-memory until acceptance, so `max_redemptions`, `first_time_transaction` and the like are enforced at
  accept time (a refusal rolls the whole acceptance back).

## Locked terms

Finalizing snapshots what the totals depend on (`locked_terms`, not exposed): each line's product name, the default tax
rates (manual tax) or the rate each price was taxed at (automatic tax), and whether the customer was tax exempt. Accepting
builds the invoice from that snapshot, so `amount_due` and every line equal the quote's computed totals even if, after
finalization:

- a product is renamed (the invoice lines keep the quoted name);
- a tax rate is archived, or the customer's default tax rates change (the quoted rates apply, also "no tax");
- tax settings (`tax_behavior`), registrations, tax rules or the customer's address change (the quoted automatic rate applies);
- a coupon or promotion code is deleted, expired or deactivated (it is still redeemed; `max_redemptions`, customer restriction
  and `first_time_transaction` are still enforced at acceptance). Coupon terms cannot be edited, so nothing else can drift.

The first invoice is what is locked; later invoices of the subscription use the current names and rates, and automatic tax
stays on for the subscription. If the customer became tax exempt (or stopped being) the quote cannot be accepted
(`400 quote_tax_status_changed`): create a new one. Quotes finalized before this was added have no snapshot and accept as before.

A price archived, or whose product was archived, after finalization still accepts and bills exactly the locked amounts (as in
Stripe); only that quote bypasses the "active prices only" rule, new quotes, subscriptions and invoice items still refuse such
prices. What cannot be billed is refused with `400`: a price row that no longer exists (`quote_price_unavailable`) or a deleted
customer (`quote_customer_unavailable`); the quote stays open. (A product with prices cannot be deleted, so archiving is the
only way a product leaves the catalog.)

## Accepting

- **Recurring lines**: `SubscriptionService::create` with the recurring lines, `collection_method`, `days_until_due`,
  `subscription_data` (`description`, `metadata`, `trial_period_days`), the quote's `discounts`, and the one-time lines as
  `add_invoice_items` (they sit on the first invoice). `payment_behavior` is `default_incomplete`, so a
  `charge_automatically` subscription stays `incomplete` until its first invoice is paid, as everywhere else.
  `quote.subscription` and `quote.invoice` (the subscription's first invoice) are set.
- **Only one-time lines**: a one-off invoice with those lines and the discounts is created, finalized and (for
  `charge_automatically`) requested; `quote.invoice` is set, `quote.subscription` stays `null`.
- **`effective_date`** (a future unix time): the subscription is created on acceptance as a trial that ends on that date,
  so it is `trialing` until then and its first paid invoice is issued on the date. If the date has passed by acceptance
  the subscription simply starts then.
- **Revisions**: `from_quote[quote]=qt_...` copies a quote that is not canceled into a new draft (same customer; any
  field you pass overrides). With `is_revision=true` (open quotes only) the draft joins the source's revision chain:
  finalizing it numbers it `QT-...-0001-2` and cancels the open quote of the chain (`quote.canceled`), and accepting
  any quote of the chain cancels its other draft and open quotes.

## Events

`quote.created`, `quote.finalized`, `quote.accepted`, `quote.canceled` (also for expiry and for a replaced source quote)
and `quote.will_expire` (once, three days before an open quote's `expires_at`; a quote finalized with less than three
days left gets it at the next engine run). `data.object` is the quote.

## Hosted page

`/q/{token}` (token only exists once the quote is open; unguessable, 64 characters, the only credential, tenant and mode
come from the stored quote). Shows the quote, its totals, what is due on acceptance and what recurs, a **Accept quote**
button (`POST /q/{token}/accept`) and a PDF link (`/q/{token}/pdf`). An accepted quote shows a confirmation and a link to
its invoice; canceled or expired quotes answer `410`. Expiry is judged on the customer's test clock time. The URL is
`hosted_quote_url` on the quote while it is open or accepted (`pdf_url` for the PDF).

## Dashboard

Billing > Quotes: list with status tabs, view page, **Create quote** (customer, line items from the catalog, collection
method, coupon or promotion code, trial days, automatic tax, expiry, header/description/footer), **Edit** (drafts made from catalog
prices with at most one discount; the rest of `subscription_data` is kept), **Finalize**, **Send link** (shows the hosted
link to copy; quotes are not emailed), **Accept** (on behalf of the customer), **Revise** (a draft revision), **Cancel**
and **PDF**. Writes need the billing write role and are audited.

## Deliberate differences from Stripe

- A quote needs a `customer` (Stripe also allows customer-less quotes).
- `discounts` is the list of `{coupon | promotion_code}` you passed, not `di_` ids; line-level `discounts`, `tax_rates`,
  `default_tax_rates`, `application_fee*`, `on_behalf_of`, `transfer_data`, `test_clock`, `lines` and
  `subscription_data_overrides` are not supported. Tax comes from the customer's default tax rates or `automatic_tax[enabled]` (no `liability`).
- `price_data` must reference an existing `product` (no `product_data`).
- Stripe turns an accepted subscription quote into a subscription schedule; here accepting creates the subscription
  directly, and `effective_date` is a trial (see above). `from_quote` supports revisions of open quotes only.
- `computed.upfront.line_items` is not nested in the quote; use `computed_upfront_line_items`.
- Extra fields: `days_until_due`, `hosted_quote_url`, `pdf_url`. The PDF is served by the API (with the key) and by the
  hosted page (with the token) instead of a file link.
- Quotes are not emailed to customers.

## Known gaps

- Credit grants and the customer balance are applied when the invoice is finalized, as for any invoice, so `amount_due` can be
  lower than the quote total for a customer who has them; the invoice `total` still equals the quote.
