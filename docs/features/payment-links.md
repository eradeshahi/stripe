# Payment links and pricing tables

Payment links (Stripe `payment_link`) are reusable public URLs that open a fresh Checkout Session for a fixed set of
prices. Pricing tables are dashboard-built, embeddable comparison tables whose buttons are payment links. Like
checkout, both only sell subscriptions (at least one recurring price) and never move money.

Code: `app/Billing/Services/PaymentLinkService.php`, `app/Billing/Services/PricingTableService.php`,
`app/Http/Controllers/PaymentLinkController.php`, `app/Http/Controllers/PricingTableController.php`,
`app/Filament/Resources/PaymentLinks`, `app/Filament/Resources/PricingTables`. Tests: `tests/Feature/PaymentLinks`.

## Payment links

### Object

`plink_...`, `object: "payment_link"`.

| Field | Notes |
|---|---|
| `active` | Inactive links show a "no longer available" page (410) and create nothing. |
| `url` | `{APP_URL}/l/{public_token}`. The 32 character token only selects the link. |
| `line_items` | Expandable. Items: `{id (li_...), price, quantity, adjustable_quantity}`. |
| `allow_promotion_codes` | Shows the promotion code field on the hosted checkout. |
| `after_completion` | `{type: "hosted_confirmation", hosted_confirmation: {custom_message}}` (default) or `{type: "redirect", redirect: {url}}`. `{CHECKOUT_SESSION_ID}` in the URL is replaced. |
| `customer_creation` | `always` or `if_required` (default). Only for links that sell one-time prices only (see [One-time links](#one-time-links)); subscription links always create a customer. |
| `billing_address_collection` | `auto` (default) or `required`. |
| `payment_method_collection` | `always` (default) or `if_required`, as on checkout sessions. |
| `subscription_data` | `{trial_period_days (1-730), description, metadata, trial_settings}`, applied to the subscription. |
| `metadata` | Copied to every checkout session the link creates. |
| `currency` | Optional on create/update (`currency=eur`): every price needs an amount in it (price currency or `currency_options`), else `400`. Without it the object shows the first price's currency. |
| `automatic_tax` | `{enabled}` (create/update). Every session the link opens has `automatic_tax[enabled]` and asks the buyer for an address unless an existing customer already has a tax location. See [Tax](#tax). |
| `restrictions` | `null`, or `{completed_sessions: {count, limit}}`. See [Restrictions](#restrictions-inactive-message-and-hosted-page-options). |
| `inactive_message` | Up to 500 characters, shown on the "no longer available" page when the link is deactivated or its limit is reached. |
| `custom_text` | `{submit, after_submit}` (each `{message}` up to 1200 characters or `null`); `shipping_address` and `terms_of_service_acceptance` are always `null`. |
| `phone_number_collection` | `{enabled}`: the hosted page asks for a phone number. |
| `livemode` | Fixed. |

`adjustable_quantity` is `{enabled, minimum, maximum}` (Stripe's names; `minimum` defaults to 0, `maximum` to 99, at most
999). The quantity must lie inside the range. It cannot be used on metered prices, which take no quantity at all.

### Restrictions, inactive message and hosted page options

- `restrictions[completed_sessions][limit]` (1 to 100 000 000): the link stops accepting sessions once `count` sessions have
  completed. `count` is read-only; it counts every session the link completed, also those before the limit was set (existing
  links were backfilled by the migration). Completion takes a row lock on the link and checks the limit under it, so a burst of
  buyers cannot pass the limit: sessions opened earlier answer `410` with the inactive message when they are submitted after the
  limit was reached. Raising or removing the limit of a link that had reached it reopens it, so it runs the check that reactivating a link
  runs: a link that pays at once needs a gateway that can collect its currency (`400 payment_gateway_unavailable`, API and the dashboard
  **Change limit** action alike; lowering a limit or editing an exhausted link without reopening it is never checked). `active` stays `true`; the link simply behaves as inactive until the limit is raised or removed (empty
  string on update, which makes `restrictions` `null` again). Visits then show the inactive page and open no session.
- `inactive_message`: replaces the default text on that page (`410`); rendered escaped. Empty string removes it.
- `custom_text[submit][message]` (next to the pay button) and `custom_text[after_submit][message]` (below it), 1200 characters
  each, rendered as escaped text. Updates merge per part; an empty message or string removes a part. `shipping_address`
  (no shipping collection) and `terms_of_service_acceptance` (no consent collection) are refused with `400 parameter_unsupported`
  because no page of this platform could show them.
- `phone_number_collection[enabled]`: the hosted page shows a required phone field (digits, spaces and `+ ( ) - .`, 5 to 20
  characters). The value is stored in `customer_details.phone` and on a customer the checkout creates (guest customers
  too); an existing `customer` of the session keeps the phone it has.
- Checkout sessions the link opens copy `custom_text` and `phone_number_collection`, and `POST /v1/checkout/sessions`
  accepts the same two parameters.

### Endpoints (`/v1`)

| Method | Path | Scope | Notes |
|---|---|---|---|
| POST | `/payment_links` | `payment_links:write` | `line_items` required (1-20), `quantity` defaults to 1. |
| POST | `/payment_links/{id}` | `payment_links:write` | Absent keys stay untouched, `metadata` merges (empty value removes a key). `line_items` may only change `quantity` and `adjustable_quantity` of existing items, addressed by `id`; the price of an item cannot change. |
| GET | `/payment_links/{id}` | `payment_links:read` | `expand[]=line_items`. |
| GET | `/payment_links` | `payment_links:read` | Standard pagination, `active` filter, `expand[]=data.line_items`. |
| GET | `/payment_links/{id}/line_items` | `payment_links:read` | `expand[]=data.price`. Not paginated (at most 20 items). Items also show `adjustable_quantity`, which Stripe's item object lacks. |

The same rules as `POST /v1/checkout/sessions` apply when a link is created or changed (one currency, one recurring
interval, no duplicate price, active prices only, `https` redirect in live mode, account redirect host allow list);
unknown parameters answer `400 parameter_unknown`.

### One-time links

A link whose prices are all one-time opens `mode=payment` checkout sessions (also available on `POST /v1/checkout/sessions`
with `mode=payment`: one-time prices only, no `subscription_data` or `payment_method_collection`). Completing one creates a
one-off invoice with the items, finalizes it and asks the merchant to collect it (`invoice.payment_requested`), exactly like a
subscription's first invoice; `checkout.session.payment_status` follows that invoice. A link with at least one recurring price
stays a subscription link (its one-time prices become first-invoice items). `subscription_data` and
`payment_method_collection` are rejected on one-time links.

The dashboard form (Payment links > New payment link) lists one-time and recurring prices; when every chosen price is one-time it hides the trial field and offers `customer_creation`.

`customer_creation` decides who the buyer is, as in Stripe:

- `if_required` (default): a buyer without a `customer` is kept as a hidden **guest** customer (`customers.guest`). The session
  has `customer: null` and `customer_details`, the guest is not listed or found by `/v1/customers` and `/search`, and no
  `customer.created` event is sent. The invoice still needs a customer row, so it points at the guest.
- `always`: a regular customer is created, listed, and `customer.created` is sent.
- A session created with an existing `customer` always uses that customer.

### Tax

One-time (`mode=payment`) sessions and links are taxed through the same paths as invoices and subscriptions:

- `automatic_tax[enabled]` (checkout sessions and payment links): `AutomaticTaxService` decides from the buyer's address, the account's registrations, rules and `tax_behavior`, and tax-exempt customers pay none. The hosted page always collects the address when the buyer has no tax location (also when `billing_address_collection` is `auto`). Example: 2 x 5000 at 10% exclusive VAT is subtotal 10 000, tax 1 000, total 11 000; an inclusive price of 11 000 stays 11 000 with `amount_tax` 1 000.
- `line_items[][tax_rates]` (checkout sessions, both modes, up to 5 ids per item): manual rates on that item only (1500 x 2 at 20% = tax 600). Cannot be combined with `automatic_tax` (`400`, `param: line_items`). Payment links take `automatic_tax` only, as in Stripe; a customer's `default_tax_rates` still apply to an existing customer.
- After completion the session and each of its line items carry `amount_tax` (inclusive tax counts) and `amount_total`; `customer_details.tax_exempt` shows the customer's status. While the session is open, `automatic_tax[enabled]` sessions show an estimate: when the customer already has a tax location (or is exempt) at creation, `amount_total`, `total_details.amount_tax` and the line items' `amount_tax` / `amount_total` include the tax from the same `AutomaticTaxService` rules and invoice math as the first invoice (after discounts, nothing during a trial), and the hosted page shows "Estimated tax". A buyer without a location (a guest on a payment link) sees the untaxed amounts and a note that tax is calculated from the address; the final tax is always recomputed at completion from the address entered, so it can differ from the estimate. Manual `tax_rates` are not part of the estimate.

### Currency

Visiting `{url}?currency=eur` (case-insensitive) opens the session in that currency when every price of the link has an
amount in it; otherwise the link's own `currency` applies, and without one the first price's. The session, its line item
amounts and the subscription or invoice all use that currency (`unit_amount`, tiers and `tax_behavior` come from the price's
`currency_options`).

Events: `payment_link.created`, `payment_link.updated` (with `previous_attributes`; an update that changes nothing
records no event). `GET /v1/checkout/sessions?payment_link=plink_...` lists the sessions a link opened.

### Visiting the URL

`GET {url}` (public, rate limited to 30 requests per minute per IP, shared with the pricing table page):

1. Looks the link up by token and switches to its account and mode. The tenant context never comes from the request.
2. Inactive link, or a price/product that was archived since, or a redirect that no longer passes the account rules:
   `410` "no longer available" page.
3. Otherwise creates a Checkout Session through `CheckoutService::create` (so every rule and the expiry are the
   session's), sets `checkout_session.payment_link`, and redirects to the hosted checkout `/c/pay/{secret}`.
   `cancel_url` is the link itself, `success_url` is the redirect URL or the hosted confirmation page.

Every visit creates a new session; unused ones expire like any other (`billing:checkout:expire`). `HEAD` requests
(link checkers, unfurlers) get `200` without a session. Optional query
parameters, as in Stripe: `prefilled_email` and `client_reference_id` (`[A-Za-z0-9_-]`, up to 200 characters); invalid
values are ignored.

`GET {url}/confirmation` is the hosted confirmation page (the account name, or the custom message).

Completing the checkout is unchanged: trial (`subscription_data.trial_period_days`), promotion code (when
`allow_promotion_codes`), adjustable quantities, `payment_behavior=default_incomplete` and the first payment through the
provider all behave as in [checkout](../specs/clocks-checkout-portal.md). `checkout.session` objects and events carry
`payment_link`.

## Pricing tables

Pricing tables are managed in the dashboard (Product catalog > Pricing tables). The API has one read endpoint,
`GET /v1/pricing_tables/{id}` (scope `pricing_tables:read`), returning the object: `id` (`prctbl_...`), `name`,
`active`, `allow_promotion_codes`, `allowed_origins`, `columns`, `url`, `public_token`, `embed_code`.

### Builder

- Up to 4 products (columns). Each column: the product, a highlight flag (at most one column), a button text (default
  "Subscribe"), free text features (one bullet per line) and up to 4 recurring prices of that product, one per billing
  interval.
- Prices that share an interval across the table form the toggle position: monthly and yearly prices give a
  Monthly/Yearly toggle; a single interval hides the toggle. Archived prices and products disappear from the page.
- **A payment link is created automatically for every price** (`metadata.pricing_table` = the table id,
  `allow_promotion_codes` from the table). Editing keeps the link of a price that stays, creates links for new prices
  and deactivates the links of removed prices; deleting the table deactivates all of them. The links are active
  exactly when the table is: deactivating the table closes them too, reactivating it reopens them. A price that leaves a table
  and comes back gets a new link. The links are ordinary payment links (visible and editable under Payment links).
- The view page shows the page URL, the embed code and a live preview.
- **Currency**: when every price shown has an amount in more than one currency (price currency plus `currency_options`),
  the page shows a currency switch (`?currency=eur` on the page URL; the first price's currency is the default). Amounts
  and the buttons follow the choice: buttons link to the payment link with `?currency=eur`. Currencies that any shown price lacks are not offered.

### Public page and embedding

`GET {APP_URL}/pricing-table/{public_token}` is server rendered Blade: responsive grid, light and dark mode through
`prefers-color-scheme`, no JavaScript needed for the toggle. Buttons are links to the payment links with `target="_top"`
because hosted checkout pages refuse framing. An inactive table answers `410`.

Embed code (shown in the dashboard and as `embed_code`):

```html
<script async src="https://billing.example.com/js/pricing-table.js"
        data-pricing-table-id="prctbl_..." data-public-token="..."></script>
```

`public/js/pricing-table.js` inserts an iframe of the page right after the script tag and resizes it from the page's
`postMessage` (checked against the page origin and the iframe window). `data-public-token` is what selects the table;
`data-pricing-table-id` is informational.

Deliberate differences from Stripe: there is no publishable key. Stripe needs one because its table talks to the API;
this page is read-only, shows only what the merchant put in the table (product names, descriptions, prices, features),
and the unguessable public token is enough. Whoever holds the token can see the table, not change anything, and cannot
reach any other data; deactivating or deleting the table closes it.

The payment link, confirmation and pricing table routes run without the session and CSRF middleware: a page view
(often on a merchant's high-traffic site) stores no session row and sets no cookie.

### Framing (CSP)

Every other hosted page (checkout, invoice, portal, payment link and its confirmation) sends
`X-Frame-Options: DENY` and `Content-Security-Policy: frame-ancestors 'none'`. The pricing table page is the one
exception: `frame-ancestors 'self' <allowed origins>` and no `X-Frame-Options`, plus `default-src 'none'`, inline styles
and a nonce for its one script (height reporting), `base-uri 'none'`, `form-action 'none'`.

`allowed_origins` is set per table (up to 10, trimmed, lower-cased, trailing `/` dropped): `https://host[:port]` with a
dotted host, `https://*.example.com` for subdomains (not `https://*.com`), and `http(s)://localhost[:port]` /
`http(s)://127.0.0.1[:port]` for development. Anything else (paths, other
schemes, quotes, whitespace, `;`) is rejected, so the value can never inject another CSP directive. With no origin only
the platform itself (the dashboard preview) can frame the table.

## Not done

Payment links: `shipping_address_collection`, `custom_text` parts `shipping_address` and `terms_of_service_acceptance` (and `consent_collection`), tax rate IDs on payment link items, manual tax rates in the open session's estimate, re-estimating tax on the page once a guest types an address (the page has no script), deleting a link (deactivate it instead). Pricing tables: a public
create/update API, per-price button text, custom colors, trial days per table (set them on the generated payment links
through the API), usage analytics.
