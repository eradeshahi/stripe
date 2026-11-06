# Multi-currency prices, automatic tax and pending updates

Three Stripe features, built on the existing price, tax-rate, invoice and subscription code. Nothing here moves money.

1. [`currency_options`](#1-currency_options-on-prices): one price, several currencies.
2. [Automatic tax](#2-automatic-tax): tax from the customer's country, without an external tax provider.
3. [`payment_behavior=pending_if_incomplete`](#3-pending-updates): a subscription change that only applies once its invoice is paid.

## 1. `currency_options` on prices

A price keeps its own `currency` as the default. `currency_options` adds amounts in other currencies:

```
POST /v1/prices
currency=usd&unit_amount=1000&recurring[interval]=month&product=prod_...
currency_options[eur][unit_amount]=900&currency_options[eur][tax_behavior]=exclusive
```

- A `per_unit` price takes exactly one of `unit_amount` / `unit_amount_decimal` per currency; a `tiered` price takes `tiers`
  (validated like the price's own tiers, using the price's `tiers_mode`). `tax_behavior` is `inclusive`, `exclusive` or
  `unspecified` (default) per currency. Keys are three-letter codes and cannot repeat the price's own currency.
- The field is only returned when expanded: `GET /v1/prices/{id}?expand[]=currency_options` (lists: `expand[]=data.currency_options`).
  The shape per currency is `{unit_amount, unit_amount_decimal, tax_behavior, custom_unit_amount: null, tiers?}`.
- `POST /v1/prices/{id}` accepts `currency_options` too: the currencies you send are added or replaced, an empty value
  (`currency_options[eur]=` or `null`) removes one, unless a subscription that is not canceled or expired bills the price
  in that currency (`400`, `param: currency_options[eur]`). Amounts of the price's own currency stay immutable. `price.updated`
  carries the old options in `previous_attributes.currency_options`.

### Which currency is billed

| Where | Currency | Amounts |
|---|---|---|
| Subscription create | `currency` parameter, else the customer's currency, else the first price's currency | every item price must support it (own currency or an option), otherwise `400 parameter_invalid` (`param: items`) |
| Existing subscription | fixed at creation (`subscription.currency`) | items, prorations, renewals, `add_invoice_items`, metered usage and the upcoming invoice all use the option for that currency |
| One-off invoice and invoice items | the invoice's currency, else `currency`, else the customer's | a `price` on an invoice item uses its option |
| `create_preview` / `upcoming` | `currency`, else the subscription's, the customer's, the first price's | as above |
| Checkout session | customer's currency, else the new `currency` parameter, else the first recurring price | `amount_*` and line item `unit_amount` use the option |
| Subscription schedule | `phases[0][currency]`, else the customer's currency, else the first price's; stored as `subscription_schedule.currency` | every phase item and `add_invoice_items` price must support it (`400`, `param: phases[n][items]`); a phase naming another currency is `400` (`phases[n][currency]`); the schedule's subscription is created in it and its renewals use the option |
| Customer portal plan switch | the subscription's currency | the offered prices are the configured ones that support it, shown with their option amounts; `decreasing_item_amount` compares option amounts; a switch scheduled for period end runs through a schedule in that currency |
| Payment link / pricing table | `payment_link.currency` (optional, every price needs an amount in it), else the first price's; a visitor can ask for another with `?currency=eur` when every price supports it | the checkout session and the subscription (or one-time invoice) are in that currency; the pricing table page shows a currency switch for the currencies all its prices share and its buttons carry the choice |

The customer's currency (set by their first subscription or invoice) always wins; asking for another one is a
`400 currency_mismatch`. A subscription for a customer without a currency, created with `currency=eur`, sets the
customer's currency to `eur`.

A currency option cannot be removed while a subscription bills the price in that currency, nor while a not started or active schedule in that currency uses the price (as a phase item or in `add_invoice_items`) in its current or a future phase (`400`, `param: currency_options[eur]`). Not covered: the portal has no flow that creates new subscriptions, only plan switches. Quotes are priced with the customer's default tax rates or, with `automatic_tax[enabled]`, automatic tax (see [quotes](quotes.md)).

## 2. Automatic tax

Simplified, provider-free Stripe Tax. Three pieces of account data decide what a customer pays:

| Data | Where it is maintained | Meaning |
|---|---|---|
| Tax settings | `GET/POST /v1/tax/settings`, dashboard Settings > Tax settings | `defaults.tax_behavior` (`inclusive` / `exclusive`), `head_office[address]` |
| Tax registrations | `/v1/tax/registrations`, dashboard Settings > Tax registrations | where the merchant collects tax, and from when until when |
| Tax rules | dashboard Settings > Tax rules | country (and optional state) to rate percentage and name, e.g. `IR` -> 10% `VAT` |

### Switching it on

`automatic_tax[enabled]=true` is accepted when creating or updating a **subscription** (every invoice of it is taxed
automatically, `subscription.automatic_tax.enabled`), when creating or updating a draft **invoice**, on **checkout
sessions**, and on `create_preview` / `upcoming`. Manual `default_tax_rates` / `tax_rates` are ignored while it is on.

### How tax is computed (per invoice line, on every recalculation of a draft)

1. **Location**: the customer's shipping address country, else the billing address country (`address[state]` is used for
   state rules). A tax exempt customer (`exempt` or `reverse`) needs no location and pays no tax.
2. **Registration**: tax is only charged when the account has a registration that is active now (`active_from <= now <
   expires_at`) for that country; a registration with a `state` only covers customers in that state.
3. **Rule**: the active rule for the customer's state, else the country-wide one. No rule means no tax.
4. **Behavior**: the line's price `tax_behavior` (the currency option's, when billed in another currency), else
   `defaults.tax_behavior`, else `exclusive`. Lines without a price use the default.
5. The rate is an ordinary `TaxRate` row (`txr_...`) flagged `automatic`, created on demand per
   (country, state, percentage, name, inclusive). Invoice lines and `total_taxes` reference it like any tax rate, so
   `TaxCalculator` rounding and inclusive/exclusive maths are unchanged. Automatic rates are not listed by `GET /v1/tax_rates`.

Worked example: `IR`, 10% VAT, registration active. An exclusive item of 10 000 gives tax 1 000, total 11 000. An
inclusive price of 11 000 gives tax 1 000 (inclusive), `subtotal_excluding_tax` 10 000, total 11 000.

### `automatic_tax` on the invoice

```json
{"enabled": true, "status": "complete", "liability": null, "disabled_reason": null}
```

- `complete`: tax was computed. Also when there is nothing to charge (no registration or rule for the place, or the
  customer is exempt): tax is zero.
- `requires_location_inputs`: the customer has no usable country. Tax is zero for now.

### Finalization without a location

As in Stripe, an invoice with `requires_location_inputs` cannot be finalized for any collection method:

- `POST /v1/invoices/{id}/finalize` -> `400 customer_tax_location_invalid` (`param: customer`); the invoice stays a draft.
  Add an address (or mark the customer tax exempt) and finalize again.
- Creating a subscription with `automatic_tax[enabled]=true`, or enabling it on one, for such a customer fails with the same error.
- Automatic finalization (renewals, `auto_advance`) does not fail the billing run: the subscription still rolls, the renewal
  stays a draft, `invoice.last_finalization_error` is set, `invoice.finalization_failed` is sent once, and finalization is
  retried every hour for 72 hours (then `auto_advance` is switched off and the merchant finalizes it by hand).

### Tax settings and registrations API

`GET /v1/tax/settings`, `POST /v1/tax/settings` (`tax.settings`): `defaults[tax_behavior]`, `head_office[address][country|line1|line2|city|state|postal_code]`
(country required when `head_office` is given). `status` is `active` once both a default behavior and a head office country exist,
otherwise `pending` with `status_details.pending.missing_fields`. `defaults[tax_code]` is accepted and ignored. Two concurrent first saves cannot fail on the unique key: the row is created with
`insertOrIgnore` and read back under lock, so both saves apply (the later one on top of the first). Each change records `tax.settings.updated`.

`POST /v1/tax/registrations` (`tax.registration`, id `taxreg_...`): `country`, `state?` (or `country_options[<country>][state]`),
`active_from` (`now` or a timestamp, required), `expires_at?`. `GET /v1/tax/registrations?status=all|active|scheduled|expired`,
`GET /v1/tax/registrations/{id}`, `POST /v1/tax/registrations/{id}` (`expires_at`, never in the past, and `active_from` while still scheduled; an expired registration cannot be changed).
`status` is computed: `scheduled`, `active` or `expired`. A second non-expired registration for the same country and state is a 400.

Restricted keys use the scopes `tax_settings` and `tax_registrations` (`read` / `write`).

## 3. Pending updates

`POST /v1/subscriptions/{id}` with `payment_behavior=pending_if_incomplete` and a change to `items` (price, quantity, added or
deleted items) and/or `trial_end` does not apply the change:

1. The prorations are invoiced right away (`billing_reason=subscription_update`, also with `proration_behavior=create_prorations`)
   and `invoice.payment_requested` goes out like for any open invoice.
2. The subscription keeps its items and shows

   ```json
   "pending_update": {"billing_cycle_anchor": null, "expires_at": 1793000000, "subscription_items": [{"id": "si_...", "object": "subscription_item", "price": "price_...", "quantity": 2, "tax_rates": []}], "trial_end": null, "trial_from_plan": null}
   ```

   `subscription_items` lists the items as they will be; `expires_at` is 23 hours away, or the end of the current period
   when that comes first. `latest_invoice` is the prorations invoice.
3. When that invoice is paid (`POST /v1/invoices/{id}/pay`, a provider callback, or a credit note that settles it) **before
   `expires_at`**, the update is applied without billing again: `customer.subscription.updated` then `customer.subscription.pending_update_applied`.
4. When `expires_at` passes (billing engine) or the invoice is voided, the update is dropped, an unpaid invoice is voided, and
   `customer.subscription.pending_update_expired` is sent (`previous_attributes.pending_update` holds the dropped update).
   The deadline is exact: a payment recorded at or after `expires_at` (judged at the time it is recorded, not a back-dated
   `paid_at`) discards the update even if the billing engine has not yet run, as in Stripe. The invoice stays paid, the
   subscription keeps its items, and `pending_update_expired` is sent once; refund or credit it as for any paid invoice.
   Requesting another items/`trial_end` change replaces the pending update the same way.

Rules (all 400 `parameter_unsupported` unless noted):

- Only `items`, `proration_behavior`, `proration_date`, `trial_end` (and `payment_behavior`) may be sent; anything else is refused.
- `collection_method=charge_automatically` only; the subscription must be `active` or `trialing`, with collection not paused (`subscription_not_updatable`).
- A change of billing interval, or from a free to a paid price, restarts the billing cycle and cannot be pending.
- Nothing to wait for means the update is applied immediately, with no `pending_update`: `proration_behavior=none`,
  any change inside a trial (except `trial_end=now`), and changes whose invoice is a net credit or zero (the credit goes to the
  customer's balance and the invoice settles at finalization).
- `trial_end=now` on a trialing subscription bills the first full period of the (new) items; the update applies and the trial
  ends when that invoice is paid, and the paid invoice is the first invoice of the new period. The period starts when the trial end was requested (the time the invoice
  covers), not when it was paid: paying three hours later does not move `current_period_start`, `billing_cycle_anchor` or
  `current_period_end`.
- A payment failure report does not drop the update; it stays until it expires, so the merchant can retry the payment.
  The prorations invoice is requested every `payment_request_interval_hours` until `expires_at` (its grace window), and
  neither a failure report nor an unpaid invoice makes the subscription `past_due` or sends `invoice.overdue`, whatever
  `renewal_grace_hours` is.
- If the update can no longer be applied when the invoice is paid (price archived meanwhile, subscription ended), the paid
  invoice stays and the update is dropped with `pending_update_expired`.

## Design decisions and differences from Stripe

- Currency options are stored on the price (`prices.currency_options`) and resolved by `Price::billedIn($currency)`, an unsaved
  copy carrying the option's amounts, so `PriceCalculator` is unchanged. Subscriptions never change currency after creation.
- Automatic tax does not read a customer's `tax` location object, IP address or postal code; it only needs a country. There
  are no tax codes, no `liability`, no per-line tax behavior override, and no reverse-charge logic beyond the customer's `tax_exempt`.
  A registration without a matching rule charges nothing instead of failing.
- `automatic_tax.status` is limited to `complete` and `requires_location_inputs` (no `failed`).
- Pending updates apply by running the normal subscription update with `proration_behavior=none`, so every validation and
  event of an update applies. `pending_update` shows a simplified `subscription_items` (`id`, `price`, `quantity`, `tax_rates`).
  The 23 hour window is capped at the current period end, so a renewal never bills the old items and then applies
  prorations of a period that is already over.
- Dashboard: Settings > Tax settings, Tax registrations and Tax rules (admins and owners edit; everyone in the account reads).
