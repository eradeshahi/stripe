# Payment methods

A `payment_method` (`pm_`) is a reference to something your payment provider holds for a customer: a card token or a
bank direct-debit mandate. The platform never stores card numbers, CVCs or bank credentials, only the provider
`provider_reference` (the token it charges) plus display details. Like the rest of the platform it moves no money:
for off-session charging it asks the configured provider driver, and that driver (or you, with the usual
`/pay` reports) settles the invoice.

## Object

```json
{
  "id": "pm_01j...", "object": "payment_method", "livemode": false,
  "type": "card",
  "provider": "external", "provider_reference": "tok_abc",
  "card": {"brand": "visa", "last4": "4242", "exp_month": 12, "exp_year": 2030},
  "billing_details": {"name": null, "email": null, "phone": null,
                      "address": {"city": null, "country": null, "line1": null, "line2": null, "postal_code": null, "state": null}},
  "customer": "cus_01j...",
  "metadata": {},
  "created": 1793000000
}
```

| `type` | Meaning | Required fields |
|---|---|---|
| `card` | A card token with display metadata supplied by you or the provider. | `provider_reference`, `card{brand,last4,exp_month,exp_year}`; `provider` defaults to `BILLING_PAYMENT_PROVIDER` |
| `external` | Any other provider token, e.g. an Iranian bank direct-debit ("pay-by-token") mandate. | `provider` (`^[a-z0-9][a-z0-9_.-]{0,39}$`), `provider_reference` |

`card` appears only on card methods. `customer` is `null` while the method is not attached and after it was detached
(`expand[]=customer` returns the customer). A `(provider, provider_reference)` pair exists once per account and mode
(`400 resource_already_exists` otherwise).

## Endpoints

Scope for restricted keys: `payment_methods` (`read` / `write`). Expanding `customer` also needs `customers:read`.

| Endpoint | Notes |
|---|---|
| `POST /v1/payment_methods` | Create from a provider token: `type`, `provider`, `provider_reference`, `card`, `billing_details`, `metadata`. Not attached to anyone yet. |
| `GET /v1/payment_methods/{id}` | Retrieve. |
| `GET /v1/payment_methods` | List, newest first. Filters `customer`, `type` (`card`, `external`); `limit`, `starting_after`, `ending_before`, `created`. |
| `GET /v1/customers/{id}/payment_methods` | Same as `?customer=` (also `type`). |
| `GET /v1/customers/{id}/payment_methods/{pm}` | Retrieve, `404 resource_missing` unless the method is attached to that customer. |
| `POST /v1/payment_methods/{id}` | Update `billing_details` (keys merge, `null` clears a key), `metadata` (Stripe merge rules), `card[exp_month]`, `card[exp_year]` (card only). |
| `POST /v1/payment_methods/{id}/attach` | `customer` (required). |
| `POST /v1/payment_methods/{id}/detach` | No parameters. |

Limits: at most 50 attached methods per customer. Unknown parameters are refused (`parameter_unknown`), including unknown
`card[...]` keys, so a card number or CVC sent by mistake (`number`, `card[number]`, `card[cvc]`) is rejected rather than
ignored. `billing_details` and `billing_details[address]` accept only the documented keys. In provider callbacks, unknown
`card` / `billing_details` keys are dropped instead.

### Attach and detach

* Attaching requires an unattached method that was never detached. **Detaching is final**: a detached method cannot be
  attached again (to the same or another customer), so a mandate token can never move between customers. Create a new
  method for a new token.
* Detaching clears the method as `invoice_settings.default_payment_method` of its customer and as
  `default_payment_method` of that customer's live subscriptions (each emits `customer.updated` /
  `customer.subscription.updated` with `previous_attributes`).
* Deleting a customer detaches all its methods.

## Defaults

`invoice_settings.default_payment_method` (customers) and `default_payment_method` (subscriptions, and schedule
`default_settings` / phases) must be the id of a payment method **attached to that customer**; anything else is
`400 resource_missing` with the offending `param`. Consequences, and the difference from before:

* Free-text values such as `pm_ref` that used to be accepted are now refused. A value equal to what is already stored
  is left alone on update (customers, subscriptions, and every id a schedule already carries in `default_settings` or
  its phases), so echoing an old record does not fail, but values that do not resolve to an attached method are
  ignored when collecting (they do not count as "a payment method on file").
* The check runs on API input. A schedule phase that starts after its method was detached still applies (the stale id
  lands on the subscription and is ignored when collecting) instead of blocking the schedule.
* A new customer cannot be created with a default (it has no methods yet): create it, attach, then update.
* `null` clears a default.
* Subscriptions and schedules are not expandable on `default_payment_method` yet (ids only).

Which method is used: the subscription's `default_payment_method`, else the customer's
`invoice_settings.default_payment_method`, and only if it is still attached. `Subscription::hasPaymentMethod()`, which
decides `trial_settings.end_behavior.missing_payment_method` at trial end, uses the same resolution, so a detached or
unknown id counts as "no payment method".

## Off-session charging

When the renewal engine finalizes a `charge_automatically` invoice (and on each payment request), it resolves the
method above and asks the gateway that tokenized it (`payment_methods.payment_gateway_id`, else the platform
provider for its own tokens) whether it can charge it (`GatewayResolver::offSession`, `GatewayDriver::canChargeOffSession`).
If so, `PaymentService::collectOffSession` creates a `payment` with `payment_method` set (new `payments.payment_method_id`,
returned as `payment_method` by the Payments API) and calls `chargeOffSession(PaymentRequest, ?PaymentMethod)`.
If no gateway can charge (none connected, inactive, no off_session capability), nothing happens and the invoice waits
for the merchant's `/pay` / `/payment_failed` reports, exactly as before.

| Provider | Behavior |
|---|---|
| `external` | Charges when the resolved method has `provider = external` and an endpoint is configured: `POST {endpoint}/charges` (see below). Without such a method the engine does not call the gateway. |
| `fake` | Always can charge, with or without a method. A token starting with `tok_decline` is declined (`card_declined`) whatever `FakeProvider::$nextOutcome` says. |
| `stripe` connection | Charges a saved `pm_` card with an `off_session` PaymentIntent ([details](payment-gateways.md#stripe-stripe)). |
| `paypal` connection | Charges a saved PayPal vault id (`provider = paypal`), only while the connection has its `vault` option on; a token PayPal deletes (`VAULT.PAYMENT-TOKEN.DELETED`) detaches the method ([details](payment-gateways.md#paypal-paypal)). |

### `POST {endpoint}/charges` (external gateway)

Same auth (`Authorization: Bearer <token>`) and `Idempotency-Key: <payment id>` as `/payments`. Body:

```json
{"payment_id": "pay_...", "livemode": false, "invoice_id": "in_...", "invoice_number": "INV-0001", "customer_id": "cus_...",
 "payment_method_id": "pm_...", "payment_method_type": "external", "payment_method": "<provider_reference>",
 "amount": 1000, "currency": "usd", "description": "Invoice INV-0001", "callback_url": "https://.../webhooks/payments/external"}
```

Response `{"reference": "...", "status": "succeeded|failed|pending", "failure_code": "...", "failure_message": "..."}`:

* `succeeded` marks the payment and invoice paid; `failed` records the failure (invoice `last_payment_error`, dunning
  as for any failed attempt). A `4xx` with `"status": "failed"` is a decline; any other non-2xx answer or an unknown
  status is a `provider_error` failure.
* `pending` keeps the payment `pending` with the gateway's `reference`; the gateway settles it later through the
  normal signed callback (`status: succeeded|failed`, matched by `payment_id` or `reference`). While a pending charge
  is younger than 72 hours the engine does not charge the invoice again and a customer-present payment of the invoice
  (hosted invoice page, portal, checkout, `POST /v1/payments`) is refused with `409 state_conflict`, so the customer is
  not charged twice. An older one is marked `canceled` before the
  next charge; if its money still arrives it pays the invoice, or `payment.requires_refund` fires when the invoice was
  paid meanwhile.

## Hosted checkout and provider callbacks

The signed provider callback may carry the reusable token of the payment that just succeeded:

```json
{"callback_id": "cb_1", "payment_id": "pay_...", "status": "succeeded", "amount": 1000, "currency": "usd",
 "payment_method_details": {"type": "card", "token": "tok_abc",
                             "card": {"brand": "visa", "last4": "4242", "exp_month": 12, "exp_year": 2030},
                             "billing_details": {"name": "Jenny Rosen"}}}
```

`payment_method_details` is optional and read only when `status` is `succeeded`. `type` defaults to `card` when `card` is
present, else `external`; `token` becomes `provider_reference`, the provider is the callback's provider. The method is
created (or reused when the token already belongs to this customer), attached to the paying customer, linked to the
payment, and becomes the customer's default when they have none and the subscription's default when the invoice's
subscription has none (each default change emits an update event, attaching emits `payment_method.attached`). A
malformed field, a token that is detached or belongs to another customer, or the 50-method cap never fail the payment:
the details are ignored and nothing is left behind (the create and attach run in their own savepoint). This covers hosted checkout, hosted invoice payments and `POST /v1/payments`.

## Events

`payment_method.attached`, `payment_method.detached` (`previous_attributes.customer`), `payment_method.updated`
(`previous_attributes` of changed fields, only when something changed). There is no `payment_method.created`
(as in Stripe) and `payment_method.automatically_updated` is not implemented. Event payloads contain
`provider_reference`; deliver them only to endpoints you trust, as with every other object.

## Customer portal

The portal home lists the customer's attached methods (display only: "Visa ending 4242", expiry, a default badge, never the
token). The `features.payment_method_update.enabled` portal-configuration flag, previously refused, is now accepted and adds
a "Make default" button per method: it sets the customer's default and the default of live subscriptions that carry one of
their own, audited as `portal.payment_method_default`. Adding or removing methods is not offered in the portal (tokens come
from your provider).

## Dashboard

Customer page, tab **Payment methods**: list (method, default badge, expiry, name, provider, id), **Set default**
(same effect as in the portal) and **Detach** (confirmation; final). Both need the `billing.write` ability
(owner, admin); viewers and developers see the list only. Tokens are not shown, and `provider_reference` is stripped from
audit-log snapshots.

## Design decisions and differences from Stripe

* No client-side tokenization: methods are created server-side from a token your provider already issued, and `card`
  holds display data only.
* `POST /v1/payment_methods` does not take `customer` (as in Stripe); attach is a separate call. Attaching again to
  the same customer returns the method unchanged (no event). Re-attaching a detached
  method is refused for every type (Stripe allows it for some).
* Detach removes the method from defaults instead of leaving dangling ids.
* `GET /v1/payment_methods` works without `customer` (Stripe requires it and `type`).
* `payment_method.automatically_updated` (card account updater) is not implemented.
* Existing free-text `default_payment_method` values stored before this feature are left as they are, are not validated
  retroactively and do not count as a method on file.

## Code map

`app/Billing/Services/PaymentMethodService.php` (lifecycle, defaults, resolution, callback attach),
`app/Http/Controllers/Api/V1/PaymentMethodsController.php`, `routes/api/payment_methods.php`, `app/Models/PaymentMethod.php`,
`app/Billing/Payments/*` (`chargeOffSession`, `canChargeOffSession`), `app/Filament/Resources/Customers/RelationManagers/PaymentMethodsRelationManager.php`,
portal in `PortalService` / `PortalController`. Tests: `tests/Feature/PaymentMethods`.
