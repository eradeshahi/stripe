# Payment gateways

Billing never depends on a gateway. Merchants may connect their own gateways (Zarinpal, Shaparak banks such as
Saman/SEP, Stripe, PayPal, ...) so customers can pay online; without one, everything runs on merchant payment reports.
Design and owner requirements: [specs/payment-gateways.md](../specs/payment-gateways.md).

## Pieces

| Piece | Where | What |
|---|---|---|
| `GatewayDriver` | `app/Billing/Payments/Gateways/GatewayDriver.php` | the contract every gateway implements (one class per gateway) |
| `AbstractGatewayDriver` | same folder | base class: holds the `GatewayConnection`, refuses every capability you do not override |
| `GatewayDefinition`, `CredentialField`, `GatewayCapability` | same folder | what a driver is: key, label, credential fields, currencies, minimum amounts, capabilities |
| `GatewayConnection` | same folder | what a driver instance is bound to: decrypted credentials, `livemode`, connection id |
| `PaymentRequest`, `PaymentRedirect`, `PaymentResult`, `RefundResult` | same folder, `app/Billing/Payments/PaymentResult.php` | values passed in and out |
| `GatewayAmount` | same folder | exact minor units <-> decimal strings (`1050` usd <-> `"10.50"`) |
| `GatewayRegistry` | same folder | `config('billing.payments.drivers')`: key => class |
| `GatewayResolver` | same folder | picks the connection for a payment (explicit, default, only one, customer choice, none) |
| `PaymentGateway` model (`pgw_`) | `app/Models/PaymentGateway.php` | a merchant's connection: driver, name, encrypted credentials, active, currencies, is_default |
| `PaymentService` | `app/Billing/Services/PaymentService.php` | start, return, webhook, off-session, refunds; all settle through one `apply()` |

The env-configured platform providers `external` and `fake` (`app/Billing/Payments/Providers`) implement the same
contract. They are used only when the account has no active connection that can collect, and keep their callback URL
`/webhooks/payments/{provider}`.

## Add a driver, step by step

1. **Class.** `app/Billing/Payments/Gateways/Drivers/ZarinpalDriver.php`, `extends AbstractGatewayDriver`. The
   constructor is inherited: `__construct(protected readonly GatewayConnection $connection)`. Do not add constructor
   parameters other than ones the container can resolve.
2. **Definition** (static, never depends on a connection):

   ```php
   public static function definition(): GatewayDefinition
   {
       return new GatewayDefinition(
           key: 'zarinpal',                     // = the config key, = payments.provider
           label: 'Zarinpal',
           credentials: [new CredentialField('merchant_id', 'Merchant ID', secret: true)],
           currencies: ['irr', 'irt'],          // lowercase; null = any
           minimumAmounts: ['irr' => 10000],    // our minor units
           capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify, GatewayCapability::Refunds],
       );
   }
   ```

3. **Register**: one line in `config/billing.php`, `'payments' => ['drivers' => ['zarinpal' => ZarinpalDriver::class]]`.
   The dashboard (Settings > Payment gateways) and `GET /v1/payment_gateways/drivers` list it at once.
4. **Credentials and mode**: `$this->connection->credential('merchant_id')` (string or null),
   `$this->connection->livemode` (false = use the gateway sandbox), `$this->connection->id` (`pgw_...`),
   `$this->connection->webhookUrl()`. Base URLs are constants of the driver chosen by `livemode`; never take a URL
   from credentials. Never log credentials or full responses that echo them.
5. **Methods** (only those your capabilities need; the rest keep the base class refusal):

   | Method | Capability | Return |
   |---|---|---|
   | `createPayment(PaymentRequest $r): PaymentResult` | `redirect` | `PaymentResult::requiresAction(PaymentRedirect::get($url), $reference)` or `PaymentRedirect::post($url, ['Token' => ...])`; `PaymentResult::failed($code, $message)` on refusal |
   | `verifyReturn(Payment $p, Request $req): PaymentResult` | `return_verify` | verify server-to-server, then `succeeded($ref, $amount, $currency)`, `failed(...)` (a decline: counts as a failed attempt), `canceled(...)` (the customer gave up: no attempt counted), `pending($ref)` |
   | `verifyWebhook(Request $req): ?PaymentResult` | `webhook` | throw `GatewayException::invalidSignature()` on a bad signature; `null` for events that are not about a payment |
   | `canChargeOffSession(?PaymentMethod $m): bool` and `chargeOffSession(PaymentRequest $r, ?PaymentMethod $m): PaymentResult` | `off_session` | charge `$m->provider_reference`; never `requires_action` (the core turns it into `authentication_required`) |
   | `refund(Payment $p, int $amount, ?string $reason): RefundResult` | `refunds` | `RefundResult::succeeded($refundId)`, `pending($refundId)` or `failed($code, $message)` |

   `PaymentRequest` carries `payment` (the `pay_` row), `invoice`, `amount` (minor units), `currency` (lowercase),
   `description`, `returnUrl`, `cancelUrl`, `customerEmail`, `customerName`, `customerPhone` and `idempotencyKey()`
   (the payment id; send it so a retried start never opens a second charge).

## Return vs webhook

- **Return** (`return_verify`): for these drivers every customer-present payment gets a single-purpose, unguessable
  `return_token`; `PaymentRequest::$returnUrl` is `/pay/return/{token}`. Give exactly that URL to the gateway as its
  callback/redirect URL. The customer comes back by GET (Zarinpal `?Authority=&Status=`, PayPal `?token=`, Stripe
  success_url) or by the bank's cross-site POST (SEP `State, RefNum, ResNum, ...`); the route accepts both, without
  CSRF or session. `verifyReturn()` must call the gateway (Zarinpal `verify`, SEP `VerifyTransaction`, Stripe session
  retrieve, PayPal capture): browser values only say *which* payment came back, never whether it succeeded. A payment
  that is already final is never verified again, so reloads and double returns are harmless; your verify must still
  tolerate a repeat ("already verified" = success). After it, the customer is redirected to the page that started the
  payment with `?payment=pay_...&payment_status=...`.
- **Webhook** (`webhook`): the gateway calls `POST /webhooks/gateways/{pgw_id}` (shown in the dashboard to register at
  the gateway). Authenticate with the connection's own credentials (Stripe-Signature HMAC, PayPal
  verify-webhook-signature with a `webhook_id` credential). Return a result with `reference` (or `paymentId`) and a
  `callbackId` (the gateway's event id): the replay ledger ignores a repeat. Unknown payments and replays are answered
  200 so gateways stop retrying.
- **POST redirects**: return `PaymentRedirect::post($url, $fields)`; the payment's `redirect_url` becomes a signed
  hosted page that auto-submits the form (nonce'd script plus a visible submit button).

Settlement rules the core enforces for every path: a success must report `amount` (our minor units) and `currency`
equal to the payment's, otherwise `amount_mismatch` blocks it; `reference` must be the gateway's globally unique id
for the payment (it is unique per driver across all accounts); events fire once, rows are locked, the driver is
called with no transaction open; an exception thrown by `createPayment` or `chargeOffSession` becomes a failed
payment (`provider_error`) and is reported, one thrown by `verifyReturn` leaves the payment unchanged.
A success may carry `paymentMethod: ['type' => 'card|external', 'token' => ..., 'card' => [...]]`; the token is saved
on the customer with `payment_gateway_id`, and renewals then charge it through the same connection (`off_session`).

## Test a driver

No test may reach a real gateway. Register the driver in `setUp()` (`config(['billing.payments.drivers.zarinpal' =>
ZarinpalDriver::class])`), create a connection with `PaymentGateway::create(['driver' => 'zarinpal', 'name' => 'Z',
'credentials' => [...]])` (test mode is the default context, so the driver must hit its sandbox host), fake the exact
request/response shapes with `Http::fake([...])`, then go through the real entry points:

- start: `postJson('/v1/payments', ['invoice' => $id, 'return_url' => ...])`, assert the outgoing request with
  `Http::assertSent()` (URL, body, amount in the gateway's unit, credentials header);
- return: `$this->get("/pay/return/{$payment->return_token}?...")` or `$this->post(...)` for bank POST-backs, assert
  that the verify call was made and the invoice is paid; assert a forged browser status alone does not pay it;
- webhook: `$this->call('POST', "/webhooks/gateways/{$gateway->id}", ..., $rawBody)` with a valid and a forged signature;
- off-session: a `PaymentMethod` with `provider` = your key and `payment_gateway_id`, then `BillingEngine::run()` at renewal.

`tests/Support/Gateways/AcmeDriver.php` is a complete reference driver and `tests/Feature/PaymentGateways` the tests
that exercise it.

## No gateway

With no active connection that can collect (and no configured platform provider), which is a normal state:

- the engine, renewals, grace (24 h), payment requests every 6 h, dunning, `past_due`, final actions: unchanged, no
  driver is called and nothing is logged;
- hosted invoice page: no pay button, the "pay using the instructions from <merchant>" note; portal: no "Pay now", a
  "Pay through <merchant>" note;
- `POST /v1/payments` and an unusable explicit `payment_gateway`: `400 payment_gateway_unavailable`;
- checkout sessions with something to pay now and payment links without a trial: `400 payment_gateway_unavailable`
  at creation (a trial session, or one with nothing due, is allowed);
- dashboard overview: a notice to report payments with `POST /v1/invoices/{id}/pay` or "Mark paid".

## Management

`/v1/payment_gateways` (scope `payment_gateways`): list, create, retrieve, update, delete, plus
`GET /v1/payment_gateways/drivers`. Credentials are encrypted with `APP_KEY`, write-only (responses show `••••1234`
for secret fields, non-secret fields in full), merged on update (an empty value removes one), never in events
(`payment_gateway.created|updated|deleted`) or audit entries. Delete is refused while a payment is pending or a
redirect is younger than 24 hours. Dashboard: Settings > Payment gateways (owner/admin, password confirmation for
connecting and for credential changes, audit log).

## Driver: PayPal (`paypal`)

International checkout through PayPal Orders v2 (`app/Billing/Payments/Gateways/Drivers/PaypalDriver.php`).
Capabilities: `redirect`, `return_verify`, `webhook`, `refunds`. No `off_session` (no vaulting): renewals of
`charge_automatically` subscriptions stay open and the customer is asked to pay, as with any redirect-only gateway.

- **Credentials** (REST app in the PayPal developer dashboard, one connection per mode): `client_id`, `client_secret`
  and, optional but needed for webhooks, `webhook_id`. A test-mode connection talks to `api-m.sandbox.paypal.com`
  with the sandbox app's credentials, a live one to `api-m.paypal.com`.
- **Register at PayPal**: a webhook pointing at the connection's `webhook_url` (`/webhooks/gateways/pgw_...`, shown in
  Settings > Payment gateways), events `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.PENDING`
  (`PAYMENT.CAPTURE.REFUNDED` may be added, it is acknowledged and ignored). Put the webhook's ID in `webhook_id`.
  No return URL is registered: it is sent with every order.
- **Flow**: create order (`intent CAPTURE`, `PayPal-Request-Id` = the `pay_` id) -> customer approves at PayPal ->
  PayPal returns to `/pay/return/{token}?token=<order id>` -> we capture server-side. `COMPLETED` pays the invoice;
  an already captured order is read back, a declined instrument fails the attempt, a voided order cancels.
  A customer who clicks "Cancel and return" goes to the page that started the payment and the payment stays open.
- **Amounts** are exact decimal strings. `JPY` is sent without decimals; `HUF` and `TWD` are whole units only, so an
  amount with a fractional part is refused (`amount_not_supported`). A capture that differs from the payment is
  refunded at once and fails the attempt (`amount_mismatch`), also when it arrives by webhook.
- **Currencies**: AUD BRL CAD CHF CNY CZK DKK EUR GBP HKD HUF ILS JPY MXN MYR NOK NZD PHP PLN SEK SGD THB TWD USD.
- **Refunds**: `POST /v1/payments/{id}/refunds` without a reference refunds the order's capture (partial amounts
  allowed, PayPal's 180-day window applies). A refund made in the PayPal dashboard is not mirrored: record it with the
  refund endpoint and its reference.
- **Webhook verification** posts the exact received body to `/v1/notifications/verify-webhook-signature`; the OAuth
  token is cached encrypted per credentials and mode and refreshed on a 401.
