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
  "provider": "stripe", "payment_gateway": "pgw_01j...", "provider_reference": "pm_1Q...", "origin": "gateway",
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

Where a method came from (none of these are Stripe fields): `payment_gateway` is the connection (`pgw_...`) whose
token it is, null for the platform provider and for methods created through the API; `provider_reference` is the
gateway token (Stripe `pm_...`, PayPal vault id, a bank mandate); `origin` is one of

| `origin` | Meaning |
|---|---|
| `checkout` | Saved with a payment the customer agreed to save it for (hosted invoice, checkout, portal, `POST /v1/payments`, platform callbacks with `payment_method_details`). |
| `setup` | Saved by a `mode=setup` checkout session or a SetupIntent at the gateway. |
| `gateway` | Added at the gateway (Stripe dashboard, Elements on your site, Stripe's customer portal, a PayPal vault) and mirrored from its signed webhook. |
| `api` | Created with `POST /v1/payment_methods`. |

A method first mirrored from the gateway's own event (`gateway`) becomes `checkout` or `setup` once the payment or setup
that saved it is processed. Methods that existed before `origin` was added are `checkout` when a payment used them,
else `api`.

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

## Methods added at the gateway

Before this, a card reached the platform only when a Checkout payment of a `charge_automatically` invoice saved it
(`setup_future_usage=off_session`). Cards added at Stripe any other way never arrived, and nothing told us which Stripe
customer was ours: Checkout created a new Stripe customer for every payment (`customer_creation=always`). Now:

* **Customer mapping.** Each connection keeps which of its gateway customers is which of ours (`gateway_customers`:
  connection, gateway customer reference, our customer; account and mode scoped; a reference never moves to another
  customer). Stripe: Checkout (payments and setups) runs under a Stripe customer we create once per customer and
  connection, with `metadata[billing_customer]` = our `cus_` id, and the customer of every confirmed PaymentIntent is
  recorded too. PayPal: the PayPal customer id vaulting returns (`vault.customer.id`) is recorded.
* **Mirroring.** The connection's signed webhook (as for payments) carries Stripe `payment_method.attached`,
  `payment_method.detached`, `payment_method.updated`, `payment_method.automatically_updated`, `setup_intent.succeeded`,
  `checkout.session.completed` of a `mode=setup` session and `customer.deleted`, and PayPal `VAULT.PAYMENT-TOKEN.CREATED`
  and `VAULT.PAYMENT-TOKEN.DELETED`. The event only names the object: the driver re-fetches it from the gateway with the
  connection's own key, in the connection's mode (an object of the other mode is ignored), and each event is processed
  once (replay ledger keyed by the gateway event id, as for payments).
* **Identity.** The gateway customer of the re-fetched object is mapped to ours through the stored mapping or, for a
  Stripe customer the mapping does not know yet, its `metadata[billing_customer]` read from Stripe; the customer is then
  looked up in the connection's own account and mode, and the mapping is stored. A setup session's own customer must
  agree with both. Unknown customers, customers of another account and conflicting answers are ignored (`200 ignored`).
* **Consent.** Only what the gateway holds for a customer is mirrored: a card attached to a Stripe customer (which takes
  `setup_future_usage`, a SetupIntent, or the merchant attaching it), a SetupIntent with `usage=off_session`, a PayPal
  account vaulted for a PayPal customer. Stripe: `card` methods only; PayPal: PayPal-account tokens only (renewals charge
  nothing else). Card numbers and CVCs never pass through here.
* **Effect.** Attaching, updating and detaching go through `PaymentMethodService`, so `payment_method.attached`,
  `payment_method.updated` (a card updater change arrives as `payment_method.updated` with `previous_attributes.card`)
  and `payment_method.detached` are sent as for any other method. A mirrored method becomes the customer's default only
  when they have none. A token attached to another customer, or detached here (detaching is final), is left alone; a
  detached event detaches it with its defaults; a late attached event after a detach changes nothing (the object is
  re-fetched). `customer.deleted` drops the mapping; the next Checkout creates a new Stripe customer.
* **Existing connections** registered their webhook before these events existed: use **Register webhook** again
  (Settings > Payment gateways, or `POST /v1/payment_gateways/{id}/register_webhook`), or add the events to the endpoint
  at the gateway by hand. Stripe customers that Checkout created before this change carry no `billing_customer`
  metadata and are not mapped unless a payment of theirs confirms them (its PaymentIntent's customer is recorded).
* **Gaps.** An event processed before its customer is mapped is acknowledged and not retried (a PayPal
  `VAULT.PAYMENT-TOKEN.CREATED` that beats the capture which maps its PayPal customer, a card attached at Stripe to a
  customer without `billing_customer` metadata); the method then arrives with the next event about it, or not at all.
  These flows are tested against faked gateway answers only; see the sandbox checklist in
  [payment-gateways.md](payment-gateways.md#before-going-live-sandbox-checks-per-gateway).

## Add a card (setup sessions)

`POST /v1/checkout/sessions` with `mode=setup`, `customer` and `success_url` (Stripe's shape; see
[api.md](../api.md#checkout-sessions)) returns a session whose `url` is Stripe Checkout in setup mode on the customer's
connection (`payment_gateway`, else the connection that knows the customer, else the one of their default method, else
the default or only one with the `setup` capability). The customer enters the card at Stripe; nothing reaches us but the
token. Their return (`/c/setup/{token}`) asks Stripe for the session and saves the card when it is complete, then
redirects to `success_url` (to `cancel_url` when nothing was saved); the `checkout.session.completed` and
`setup_intent.succeeded` webhooks save it too if the customer never comes back. Either way it is saved once, with
`origin` `setup`, and the session becomes `complete` with `payment_method` set. An expired session is not completed,
but a card Stripe still saved for it is mirrored like any card added at Stripe.

```bash
curl https://billing.example.com/v1/checkout/sessions -u sk_test_...: \
  -d mode=setup -d customer=cus_01j... -d success_url="https://shop.example.com/cards?session={CHECKOUT_SESSION_ID}"
```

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
(as in Stripe). Stripe's `payment_method.automatically_updated` is mirrored as `payment_method.updated`. Event payloads contain
`provider_reference`; deliver them only to endpoints you trust, as with every other object.

## Customer portal

The portal home lists the customer's attached methods (display only: "Visa ending 4242", expiry, a default badge, never the
token). The `features.payment_method_update.enabled` portal-configuration flag, previously refused, is now accepted and adds
a "Make default" button per method: it sets the customer's default and the default of live subscriptions that carry one of
their own, audited as `portal.payment_method_default`. With that flag on and a connection that can open a setup session
for the customer (Stripe), the portal also shows **Add a card**: it opens a `mode=setup` checkout session and sends the
customer to Stripe, who comes back to the portal; the card is saved as above. Removing methods is not offered in the portal.

## Dashboard

Customer page, tab **Payment methods**: method, default badge, card brand, last 4 and expiry, name, gateway connection
(its name, else the provider), origin, token (`provider_reference`, copyable), added at, id; **Set default** (same effect
as in the portal) and **Detach** (confirmation; final). Both need the `billing.write` ability (owner, admin); viewers and
developers see the list only. The token is what the gateway charges, not card data; `provider_reference` is still
stripped from audit-log snapshots, and the portal never shows it.

## Design decisions and differences from Stripe

* No client-side tokenization: methods are created server-side from a token your provider already issued, mirrored
  from the gateway, or saved on the gateway's own page (setup sessions); `card` holds display data only.
* `POST /v1/payment_methods` does not take `customer` (as in Stripe); attach is a separate call. Attaching again to
  the same customer returns the method unchanged (no event). Re-attaching a detached
  method is refused for every type (Stripe allows it for some).
* Detach removes the method from defaults instead of leaving dangling ids.
* `GET /v1/payment_methods` works without `customer` (Stripe requires it and `type`).
* Stripe's card updater (`payment_method.automatically_updated`) is mirrored, but sent as `payment_method.updated`.
* Only Stripe `card` methods and PayPal-account vault tokens are mirrored; other Stripe types (SEPA, ACH, Link) and
  PayPal card tokens are ignored.
* Existing free-text `default_payment_method` values stored before this feature are left as they are, are not validated
  retroactively and do not count as a method on file.

## Code map

`app/Billing/Services/PaymentMethodService.php` (lifecycle, defaults, resolution, callback attach, `mirror()`),
`app/Billing/Services/SetupSessionService.php` (setup sessions and their return), `app/Billing/Payments/GatewayCustomers.php`
and `app/Models/GatewayCustomer.php` (customer mapping), `app/Billing/Payments/Gateways/PaymentMethodNotice.php`,
`app/Http/Controllers/Api/V1/PaymentMethodsController.php`, `routes/api/payment_methods.php`, `app/Models/PaymentMethod.php`,
`app/Billing/Payments/*` (`chargeOffSession`, `canChargeOffSession`), `app/Filament/Resources/Customers/RelationManagers/PaymentMethodsRelationManager.php`,
portal in `PortalService` / `PortalController`. Tests: `tests/Feature/PaymentMethods`.
