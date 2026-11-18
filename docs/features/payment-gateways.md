# Payment gateways

Billing never depends on a gateway. Merchants may connect their own gateways (Zarinpal, Shaparak banks: Saman/SEP,
Mellat/Behpardakht, Parsian/PEC, Pasargad/PEP, Stripe, PayPal, ...) so customers can pay online; without one, everything runs on merchant payment reports.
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
| `PaymentService` | `app/Billing/Services/PaymentService.php` | start, return, webhook, off-session, refunds, reconciliation; all settle through one `apply()` |
| `PaymentReconciler` | `app/Billing/Services/PaymentReconciler.php` | `billing:payments:reconcile`: asks the gateway about payments still open, cancels abandoned ones |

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
   `$this->connection->livemode` (false = use the gateway sandbox; set `sandbox: true` in the definition only when the
   gateway has an official sandbox, otherwise test-mode connections are served by the built-in simulator and your
   driver is never called in test mode, see [sandbox.md](sandbox.md#payments-in-test-mode)), `$this->connection->id` (`pgw_...`),
   `$this->connection->webhookUrl()`. Base URLs are constants of the driver chosen by `livemode`; never take a URL
   from credentials. Never log credentials or full responses that echo them.
5. **Methods** (only those your capabilities need; the rest keep the base class refusal):

   | Method | Capability | Return |
   |---|---|---|
   | `createPayment(PaymentRequest $r): PaymentResult` | `redirect` | `PaymentResult::requiresAction(PaymentRedirect::get($url), $reference)` or `PaymentRedirect::post($url, ['Token' => ...])`; `PaymentResult::failed($code, $message)` on refusal |
   | `verifyReturn(Payment $p, Request $req): PaymentResult` | `return_verify` | verify server-to-server, then `succeeded($ref, $amount, $currency)`, `failed(...)` (a decline: counts as a failed attempt), `canceled(...)` (the customer gave up: no attempt counted), `pending($ref)` |
   | `returnDetails(Payment $p, Request $req): array` | `return_verify` (optional) | values of the return a later lookup needs (SEP `RefNum`, trace number), stored as `provider_details` before `verifyReturn()` runs; default `[]` |
   | `lookupPayment(Payment $p): ?PaymentResult` | any (optional) | reconciliation: ask the gateway server-to-server for the outcome, completing it (verify, capture) as the return would; `null` = nothing decided; default `null` (the payment is then only canceled at the cut-off) |
   | `verifyWebhook(Request $req): ?PaymentResult` | `webhook` | throw `GatewayException::invalidSignature()` on a bad signature; `null` for events that are not about a payment |
   | `canChargeOffSession(?PaymentMethod $m): bool` and `chargeOffSession(PaymentRequest $r, ?PaymentMethod $m): PaymentResult` | `off_session` | charge `$m->provider_reference`; never `requires_action` (the core turns it into `authentication_required`); a charge that needs the customer is `failed('authentication_required')` |
   | `verifyWebhook()` returning `PaymentResult::paymentMethodDeleted($token, $eventId)` | `webhook` (optional) | the gateway deleted a saved token: the core detaches the payment method of this connection with that `provider_reference` (once; a repeat changes nothing) |
   | `verifyWebhook()` returning `PaymentResult::paymentMethod(PaymentMethodNotice, $eventId)` | `webhook` (optional) | a saved method the gateway holds for one of its customers, re-fetched from the gateway: `ATTACHED` (with the gateway customer, display details and an origin), `DETACHED`, or `CUSTOMER_DELETED`; the core maps the gateway customer to ours and attaches, updates or detaches through `PaymentMethodService::mirror()` ([details](payment-methods.md#methods-added-at-the-gateway)) |
   | `createSetup(SetupRequest $r): PaymentResult` and `verifySetup(CheckoutSession $s): ?PaymentMethodNotice` | `setup` | open the gateway's save-a-method page for a `mode=setup` checkout session (`requiresAction($redirect, $sessionReference, $gatewayCustomer)`), and on the return ask the gateway whether it saved one |
   | `refund(Payment $p, int $amount, ?string $reason): RefundResult` | `refunds` | `RefundResult::succeeded($refundId)`, `pending($refundId)` or `failed($code, $message)`; `$amount` is in `$p->collectedCurrency()` (the reported currency of an unkept mismatch) |
   | `registerWebhook(string $url, ?string $replaces): WebhookRegistration` and `removeWebhook(string $id): void` | `webhook_registration` | create the endpoint for `$url` with the connection's own credentials (after deleting `$replaces` and any endpoint already at `$url`) and return its id plus the credentials it fills; mark those credential fields `fromRegistration: true`. Throw `GatewayException::registrationFailed($message)` with a message safe to show; removing an endpoint that is already gone is not an error |
| `verifyWebhook()` returning `PaymentResult::refunded(...)` with `RefundNotice`s | `refund_webhooks` | refunds made at the gateway, mirrored by the core; with this capability the gateway owns the status of the refunds it issued or reported (`issued_via` `gateway` or `mirrored`), so the merchant cannot change those by hand; refunds the merchant recorded stay the merchant's |

   `PaymentRequest` carries `payment` (the `pay_` row), `invoice`, `amount` (minor units), `currency` (lowercase),
   `description`, `returnUrl`, `cancelUrl`, `customerEmail`, `customerName`, `customerPhone` and `idempotencyKey()`
   (the payment id; send it so a retried start never opens a second charge), plus `gatewayCustomer`: the customer at
   this connection already mapped to the invoice's customer. A result may carry `gatewayCustomer` back (the customer
   the gateway created or charged under); the core stores it in the connection's customer mapping (`gateway_customers`).

### Capabilities of the included drivers

| Driver | `redirect` | `return_verify` | `webhook` | `off_session` | `refunds` | `refund_webhooks` | `webhook_registration` | `setup` |
|---|---|---|---|---|---|---|---|---|
| Zarinpal (`zarinpal`) | yes | yes | - | - | - | - | - | - |
| SEP (`sep`) | yes (POST) | yes | - | - | - | - | - | - |
| Stripe (`stripe`) | yes | yes | yes | saved cards (`pm_`) | yes | yes | yes | Checkout `mode=setup` |
| PayPal (`paypal`) | yes | yes | yes | vaulted PayPal accounts, only with the connection's `vault` option on | yes | yes | yes | - |

`off_session` is declared per driver; whether a given saved method can be charged is `canChargeOffSession()` of its
own connection. A connection that cannot charge it (PayPal without `vault`) is skipped and the invoice waits for the
customer or the merchant's report, as with any redirect-only gateway.

## Return vs webhook

- **Return** (`return_verify`): for these drivers every customer-present payment gets a single-purpose, unguessable
  `return_token`; `PaymentRequest::$returnUrl` is `/pay/return/{token}`. Give exactly that URL to the gateway as its
  callback/redirect URL. The customer comes back by GET (Zarinpal `?Authority=&Status=`, PayPal `?token=`, Stripe
  success_url) or by the bank's cross-site POST (SEP `State, RefNum, ResNum, ...`); the route accepts both, without
  CSRF or session. `verifyReturn()` must call the gateway (Zarinpal `verify`, SEP `VerifyTransaction`, Stripe session
  retrieve, PayPal capture): browser values only say *which* payment came back, never whether it succeeded. A payment
  that is already final is never verified again, so reloads and double returns are harmless; your verify must still
  tolerate a repeat ("already verified" = success). The one exception is a payment canceled because the customer
  started a newer attempt (another tab or gateway): while its invoice is still open it is verified, so money paid on
  the older attempt pays the invoice. After it, the customer is redirected to the page that started the
  payment with `?payment=pay_...&payment_status=...`.
- **Webhook** (`webhook`): the gateway calls `POST /webhooks/gateways/{pgw_id}` (shown in the dashboard to register at
  the gateway). Authenticate with the connection's own credentials (Stripe-Signature HMAC, PayPal
  verify-webhook-signature with a `webhook_id` credential). Return a result with `reference` (or `paymentId`) and a
  `callbackId` (the gateway's event id): the replay ledger ignores a repeat. Unknown payments and replays are answered
  200 so gateways stop retrying.
- **POST redirects**: return `PaymentRedirect::post($url, $fields)`; the payment's `redirect_url` becomes a signed
  hosted page that auto-submits the form (nonce'd script plus a visible submit button).

Settlement rules the core enforces for every path: a success must report `amount` (our minor units) and `currency`
equal to the payment's. Otherwise the payment fails with `failure_code` `amount_mismatch`, the reported values are
kept in `provider_details` (`reported_amount`, `reported_currency`), `payment.failed` and `payment.requires_refund`
are emitted (nobody refunded that money) and the invoice is left as it is: not paid, no dunning attempt counted. The
payment gets `requires_refund_at` and the dashboard marks it "Refund required" (filter "Refund required" on the
payments list, `GET /v1/payments?requires_refund=true`), as it does for money collected for an invoice that was
already paid or void, and for the part of a payment the merchant reported under its `provider_reference` for less
than the gateway collected (`provider_details.over_collected_amount`, see [Known gaps](#known-gaps)). To close it, refund the collected money: `POST /v1/payments/{id}/refunds` with the `reference`
of a refund made at the gateway, or without one to issue it through the driver when it has `refunds`; the amount is
at most `reported_amount`, in `reported_currency`. Once the refunds cover it (for an over-collection: reach
`over_collected_amount`), `requires_refund_at` is cleared. Drivers that refund or reverse a mismatch themselves (every driver below)
return `failed('amount_mismatch')` instead and get no `payment.requires_refund`. Platform callbacks
(`/webhooks/payments/{provider}`) still answer `400 amount_mismatch` and store nothing: they are reports the sender
can correct and send again, and their amount is optional. `reference` must be the gateway's globally unique id
for the payment (it is unique per driver across all accounts); events fire once, rows are locked, the driver is
called with no transaction open; an exception thrown by `createPayment` or `chargeOffSession` becomes a failed
payment (`provider_error`) and is reported, one thrown by `verifyReturn` leaves the payment unchanged.
A success may carry `paymentMethod: ['type' => 'card|external', 'token' => ..., 'card' => [...]]`; the token is saved
on the customer with `payment_gateway_id`, and renewals then charge it through the same connection (`off_session`):
Stripe `pm_` cards, PayPal vault ids.

## Reconciliation (`billing:payments:reconcile`)

Scheduled every 10 minutes (`withoutOverlapping`, `onOneServer`). It only looks at payments of merchant connections
(`payment_gateway_id` set), never at the platform providers, so an account without connections causes no gateway call.

- **Lookups**: payments still `requires_action` or `pending` with a `provider_reference`, older than
  `billing.payments.reconcile.min_age_minutes` (5, `BILLING_PAYMENT_RECONCILE_MIN_AGE_MINUTES`) and younger than
  `cutoff_hours` (48, `BILLING_PAYMENT_RECONCILE_CUTOFF_HOURS`), whose invoice can still be paid (open or
  uncollectible: nothing is verified or captured for an invoice that no longer needs the money), or whose invoice
  the merchant paid with a report under this payment's own `provider_reference` (that report is this money: the
  payment settles as the same money, no second ledger row, no `requires_refund` unless the report was for less). The driver's
  `lookupPayment()` answers and the result goes through the same `apply()` as a return: row locks, the amount check,
  the invoice paid once, events once; a decline the gateway reports counts as a failed attempt, as on a return.
  Each payment is asked at most every 9 minutes, older ones less often (a quarter of their age: about every 6 hours
  at 24 hours); `reconciled_at` records the last question.
- **Abandoned**: after the cut-off a payment still `requires_action`, or `pending` without a reference, is canceled
  with `failure_code` `abandoned`; the invoice is untouched and no event is sent. Money that still arrives later
  (a webhook, the customer's return) revives it as for any canceled payment: it pays the invoice if it is still open,
  else `payment.requires_refund`. A `pending` charge the gateway accepted (an off-session payment still processing)
  is not canceled here: the 72-hour in-flight rule of `collectOffSession` applies to it.
- **Failures**: work runs in chunks of 100; a driver exception for one payment is reported (`report()`) and the run
  continues. The command prints `Checked N payment(s): S settled, A abandoned, E error(s).`

Per driver (Mellat, Parsian and Pasargad: see their sections): Zarinpal first asks `inquiry.json` about the stored authority and calls `verify.json` only when it answers
`PAID` or `VERIFIED` (so an authority the customer is still paying is never verified early; only `100`/`101` settles,
anything else decides nothing); SEP repeats `VerifyTransaction` with the `RefNum` the bank
posted back (without one nothing is asked: the bank never confirmed a transaction and reverses it itself); Stripe
retrieves the Checkout Session (`cs_`) or the PaymentIntent of a processing renewal charge (`pi_`); PayPal reads the
order and captures an `APPROVED` one with `PayPal-Request-Id` = the `pay_` id, the same key as the return.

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
`GET /v1/payment_gateways/drivers` and `POST /v1/payment_gateways/{id}/register_webhook`. Credentials are encrypted with `APP_KEY`, write-only (responses show `••••1234`
for secret fields, non-secret fields in full), merged on update (an empty value removes one), never in events
(`payment_gateway.created|updated|deleted`) or audit entries. Delete is refused while a payment is pending or a
redirect is younger than 24 hours. Dashboard: Settings > Payment gateways (owner/admin, password confirmation for
connecting and for credential changes, audit log).

## Zarinpal (`zarinpal`)

Iranian gateway, API v4. Capabilities: `redirect`, `return_verify`, `refunds`. No webhook, no off-session charges.

- **Credentials**: `merchant_id` (the 36-character merchant code of the gateway in the Zarinpal panel; stored encrypted,
  shown masked) and, optional, `access_token` (a Zarinpal panel access token allowed to create refunds). The label, field and description follow the interface language (`Zarinpal` in English,
  `زرین‌پال` in Persian, from `lang/fa.json`). A test-mode connection talks to `sandbox.zarinpal.com`, a live one to `payment.zarinpal.com`.
- **URLs to register**: none for callbacks (the callback URL is sent with each request: `/pay/return/{token}`).
  In the Zarinpal panel the merchant's domain must match the site that serves `/pay/return/...`, and the server's
  IP must not be blocked by the gateway's IP allowlist, if one is enabled.
- **Currencies**: `irr` and `irt`, sent as `IRR` / `IRT` with the integer amount unchanged. Minimum 10 000 IRR / 1 000 IRT.
- **Flow**: `POST /pg/v4/payment/request.json` -> redirect to `/pg/StartPay/{authority}`; the customer returns with
  `?Authority=&Status=OK|NOK`; the driver always calls `verify.json` (code 100 = paid, 101 = already verified = paid).
  A failed verify after `Status=NOK` is a cancellation (no failed attempt counted); after `OK` it is a failure whose
  `failure_code` maps the Zarinpal code (`-50` amount_mismatch, `-51` payment_failed, `-54` authority_invalid, others
  `zarinpal_<n>`). An Authority that is not the payment's is ignored. Reconciliation runs the same verify
  without the customer, but only after `inquiry.json` reports the authority paid.
- **Metadata**: `order_id` = invoice number, `email`, and `mobile` (only when it normalizes to `09xxxxxxxxx`).
- **Refunds**: with `access_token`, `POST /v1/payments/{id}/refunds` without a reference calls the GraphQL mutation
  `AddRefund` (`https://next.zarinpal.com/api/v4/graphql/`, `Authorization: Bearer <access_token>`; test connections
  use `sandbox.zarinpal.com/api/v4/graphql/`, a placeholder) with `session_id` = the `ref_id` verify returned (kept in
  `provider_details.ref_id` since this release; older payments have none and are refused with
  `zarinpal_session_unknown`), the amount in rials (IRT x 10), `method` `PAYA` and `reason` `CUSTOMER_REQUEST`
  (`DUPLICATE_TRANSACTION` for reason `duplicate`). Minimum 20,000 IRR. The refund is recorded under Zarinpal's refund
  `id`, `pending` unless `timeline.refund_status` already says done or failed; Zarinpal sends no refund webhook, so
  the merchant settles a pending one by hand (`POST /v1/payments/{id}/refunds/{re}`). A GraphQL error or a 401 fails
  the request (`gateway_refund_failed`) without a ledger row. Zarinpal takes no idempotency key: when a refund call
  times out, look in the Zarinpal panel before trying again. Without `access_token` the API answers as before (400,
  pass the `reference` of a refund you made) and refunds are only recorded.

## Saman Electronic Payment (SEP, `sep`)

Shaparak card gateway of Saman Bank (`app/Billing/Payments/Gateways/Drivers/SepDriver.php`). Capabilities: `redirect`
(POST form), `return_verify`. No webhook, no off-session, no gateway refunds (see below). Rial (`irr`) only, minimum
10,000 IRR. The amount is sent as an integer number of rials.

- **Credential to enter**: `terminal_id` (the terminal number Saman issues). Nothing else is stored; SEP authenticates
  by terminal plus the IP address whitelisted at the bank.
- **To register at the bank**: the server's outbound IP for the token and verify calls. No callback URL: the return
  URL is sent with every token request (`/pay/return/{token}`, unguessable, bound to one payment).
- **Flow**: `POST /onlinepg/onlinepg {action: token, TerminalId, Amount, ResNum = pay_ id, RedirectUrl, CellNumber?}` ->
  `{status: 1, token}` (the token is the payment's `provider_reference`) -> the customer is sent a POST form
  `Token` to `/OnlinePG/OnlinePG` -> the bank POSTs `State, Status, RefNum, ResNum, TraceNo, Amount, SecurePan` to the
  return URL -> `VerifyTransaction {RefNum, TerminalNumber}` decides: `ResultCode 0` and `OrginalAmount` equal to the
  invoice amount settles. Browser values are never trusted: `State=OK` with an unconfirmed `RefNum` settles nothing;
  `CanceledByUser` is a cancel (no dunning attempt); any other non-OK state is a decline.
- **Amount mismatch**: a verified amount different from the invoice is reversed immediately with `ReverseTransaction`
  and the payment fails with `amount_mismatch` (`amount_mismatch_not_reversed` if the reversal call itself was
  refused: the merchant must reverse it in the SEP panel). Verification code 2 (already verified) leaves the payment
  untouched, and an unreachable bank leaves it unchanged so the customer's reload retries.
- **Refunds**: SEP's reverse works only on unsettled transactions and fully, so the driver does not declare `refunds`;
  refunds are recorded as for any gateway without that capability.
- **Hosts**: live `https://sep.shaparak.ir`; test connections use `SepDriver::TEST_BASE`
  (`https://sandbox.sep.shaparak.ir`), a placeholder: SEP publishes no open sandbox, so confirm the host of the
  bank-issued test terminal and change that one constant. Hosts are never taken from credentials.
- **Reconciliation**: the payment's `provider_reference` is the SEP token. The bank's `RefNum`, `TraceNo` and `Rrn` are
  stored in `provider_details` (`ref_num`, `trace_no`, `rrn`) when the bank posts back, before the verify call, so a
  verify that timed out is repeated by `billing:payments:reconcile`; a successful verify replaces the trace number and
  RRN with the bank's verified `StraceNo`/`RRN`. They are in the API (`provider_details`) and on the dashboard payment
  page to match the bank statement. A verify answered with code 2 (already verified) still decides nothing: SEP does
  not say which order it belongs to, so a `RefNum` replayed from another payment must not settle this one.

## Mellat / Behpardakht (`mellat`)

Shaparak card gateway of Bank Mellat (`app/Billing/Payments/Gateways/Drivers/MellatDriver.php`), SOAP
(`/pgwchannel/services/pgw`, namespace `http://interfaces.core.sw.bps.com/`, the envelope built with Http).
Capabilities: `redirect` (POST form), `return_verify`. Rial only, minimum 10,000 IRR, amounts sent as integer rials.

- **Credentials**: `terminal_id`, `username`, `password` (all secret). Register the server's outbound IP at the bank.
- **Order id**: Mellat wants a numeric `orderId` unique per terminal. It is derived from the `pay_` id (the first 60
  bits of its SHA-256), so a retried start is refused by the bank as a duplicate; it is kept as
  `provider_details.order_id` to find the payment in the bank panel.
- **Flow**: `bpPayRequest {terminalId, userName, userPassword, orderId, amount, localDate (Ymd, Tehran), localTime
  (His), additionalData = "Invoice <number>", callBackUrl = /pay/return/{token}, payerId 0}` -> `"0,<RefId>"` (the
  RefId is the `provider_reference`) -> POST form `RefId` to `/pgwchannel/startpay.mellat` -> the bank POSTs
  `RefId, ResCode, SaleOrderId, SaleReferenceId, CardHolderPan, FinalAmount` -> `bpVerifyRequest` then
  `bpSettleRequest` with `orderId = saleOrderId` and `saleReferenceId`. `0` or `43` (already verified) and `0` or `45`
  (already settled) settle: the order and the sale reference tie a repeat to this payment, so accepting it is safe.
- **Browser values**: a `RefId` or `SaleOrderId` that is not the payment's is ignored. `ResCode 17` is a cancel (no
  attempt counted), any other non-zero code a decline; nothing is settled without the bank's verify.
- **Reversal**: verify returns no amount. When the posted `FinalAmount` differs from the payment, or settle is refused,
  `bpReversalRequest` runs and the payment fails with `amount_mismatch` or `settle_failed` (`..._not_reversed` when
  the reversal was refused too: reverse it in the bank panel). An outage leaves the payment unchanged.
- **Reconciliation**: `SaleReferenceId` and the posted amount are kept at the post-back
  (`provider_details.sale_reference_id`, `posted_amount`), so a verify or settle whose answer was lost is repeated by
  `billing:payments:reconcile`; without a sale reference nothing is asked (the bank reverses unverified sales itself).
- **Refunds**: record-only. **Hosts**: live `https://bpm.shaparak.ir`; `MellatDriver::TEST_BASE`
  (`https://sandbox.bpm.shaparak.ir`) is a placeholder, as for SEP.

## Parsian / PEC (`parsian`)

Shaparak card gateway of Parsian Bank (`ParsianDriver`), SOAP NewIPGServices (document/literal, parameters in
`requestData`, `SOAPAction` = namespace/operation). Capabilities: `redirect` (GET), `return_verify`. Rial only, minimum
10,000 IRR.

- **Credentials**: `pin` (the merchant PIN, sent as `LoginAccount`). Register the server's outbound IP at the bank.
- **Order id**: numeric, derived from the `pay_` id as for Mellat, kept as `provider_details.order_id`.
- **Flow**: `SalePaymentRequest` (`/NewIPGServices/Sale/SaleService.asmx`) `{LoginAccount, Amount, OrderId,
  CallBackUrl, AdditionalData, Originator = mobile 09xxxxxxxxx or empty}` -> `Status 0` and `Token > 0` (the token is
  the `provider_reference`) -> GET `/NewIPG/?Token=<token>` -> the bank POSTs `Token, OrderId, status, RRN, Amount,
  STraceNo, ...` -> `ConfirmPayment` (`/NewIPGServices/Confirm/ConfirmService.asmx`) `{LoginAccount, Token}`: `Status 0`
  or `-1533` (already confirmed, for this token) settles; its `RRN` is kept.
- **Browser values**: another `Token` or `OrderId` is ignored; `status -138` is a cancel; any other non-zero status or
  a missing `RRN` is a decline and is not confirmed.
- **Reversal**: confirm returns no amount. A posted `Amount` (commas allowed) that differs from the payment is
  reversed with `ReversalRequest` (`/NewIPGServices/Reverse/ReversalService.asmx`, `{LoginAccount, Token}`; `0`,
  `-102` and `-1551` count as reversed): `amount_mismatch`, or `amount_mismatch_not_reversed`.
- **Reconciliation**: `RRN`, `STraceNo` and the posted amount are kept at a successful post-back (`rrn`, `trace_no`,
  `posted_amount`); reconciliation repeats `ConfirmPayment` only for those.
- **Refunds**: record-only. **Hosts**: live `https://pec.shaparak.ir`; `ParsianDriver::TEST_BASE`
  (`https://sandbox.pec.shaparak.ir`) is a placeholder.

## Pasargad / PEP (`pasargad`)

Shaparak card gateway of Bank Pasargad (`PasargadDriver`), the JSON REST API "dorsa1". Capabilities: `redirect` (GET
to the bank's url), `return_verify`. Rial only, minimum 10,000 IRR.

- **Credentials**: `terminal_number`, `username`, `password`. Each request first asks `POST /token/getToken
  {username, password}` for a bearer token, used only for the calls of that request (never stored or logged).
- **Flow**: `POST /api/payment/purchase {invoice, invoiceDate (Y/m/d H:i:s, Tehran), amount, callbackApi =
  /pay/return/{token}, description, mobileNumber?, payerMail?, serviceCode 8, serviceType PURCHASE, terminalNumber}`
  -> `resultCode 0, data {urlId, url}`; the `urlId` is the `provider_reference` and `url` must be https on the bank's
  host, else the start fails (`gateway_error`). `invoice` is numeric, derived from the `pay_` id
  (`provider_details.order_id`). The customer comes back with `invoiceId` (and `status`); another invoice is ignored.
  `POST /api/payment/confirm-transactions {invoice, urlId}` always decides: `resultCode 0` with `data.amount` equal to
  the payment settles (`reference_number`, `track_id` kept); `13029` (already confirmed) settles with the amount
  `payment-inquiry` reports. A confirm that fails after a non-success `status` is a cancel, after `success` a failure.
- **Reversal**: a confirmed amount that differs from the payment is reversed with
  `POST /api/payment/reverse-transactions {invoice, urlId}` (`amount_mismatch`, `amount_mismatch_not_reversed`).
- **Reconciliation**: `POST /api/payment/payment-inquiry {invoiceId}`; only `data.status 0` (paid) leads to a confirm,
  anything else decides nothing.
- **Refunds**: record-only. **Hosts**: live `https://pep.shaparak.ir/dorsa1`; `PasargadDriver::TEST_BASE`
  (`https://sandbox.pep.shaparak.ir/dorsa1`) is a placeholder.

### Adding another Shaparak bank

Copy the closest driver (`SepDriver`: JSON and a POST form; `MellatDriver`, `ParsianDriver`: SOAP built with Http;
`PasargadDriver`: REST with a bearer token), then change `definition()`, the requests and the field names read back.
Keep the rules: the reference is the bank's unique token, the verified amount must equal `$payment->amount` (reverse
otherwise), `canceled()` for a customer who gave up, a numeric order id derived from the `pay_` id when the bank wants
one, and one line in `config/billing.php`. No other code changes.

## Stripe (`stripe`)

`app/Billing/Payments/Gateways/Drivers/StripeDriver.php`. International cards and wallets through Stripe Checkout.
Capabilities: redirect, return verification, webhook, off-session, refunds, refund webhooks.

- **Credentials**: `secret_key` (`sk_test_...`/`sk_live_...`, or a restricted `rk_` key allowed to write Checkout Sessions,
  Customers, PaymentIntents, Refunds and to read PaymentMethods and SetupIntents) and `webhook_secret` (`whsec_...`). Test and live are separate
  connections: a key whose prefix does not match the connection mode is refused without calling Stripe, and every
  Stripe object must carry the same `livemode`.
- **Webhook endpoint (automatic)**: a connection created without `webhook_secret` creates its own endpoint with the
  secret key (`POST /v1/webhook_endpoints`: the connection's `/webhooks/gateways/{pgw_id}` URL, the events below, the
  driver's API version `2024-06-20`, metadata `payment_gateway`) and stores the returned `whsec_...`. Endpoints of the
  account with that URL or that metadata are deleted first, as Stripe shows a secret only when it creates one. A
  restricted key needs write access to Webhook Endpoints, or registration fails (see [Webhook registration](#webhook-registration)).
- **Register at Stripe by hand** (a `webhook_secret` typed with the connection makes it manual): Developers > Webhooks >
  add endpoint with the webhook URL shown for the connection (`/webhooks/gateways/{pgw_id}`), events
  `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`,
  `checkout.session.expired`, `payment_intent.succeeded`, `payment_intent.payment_failed`, for refunds made in the
  Stripe dashboard `charge.refunded`, `refund.created`, `refund.updated`, `refund.failed`, `charge.refund.updated`, and
  for saved cards `payment_method.attached`, `payment_method.detached`, `payment_method.updated`,
  `payment_method.automatically_updated`, `setup_intent.succeeded`, `customer.deleted` (`StripeDriver::WEBHOOK_EVENTS`).
  **Connections registered before the saved-card events were added must use "Register webhook" again** (dashboard
  action or `POST /v1/payment_gateways/{id}/register_webhook`), or add those events to their endpoint at Stripe by hand;
  until then cards added at Stripe are not mirrored. Create the connection first (the URL needs its id), then paste the signing secret
  into it. Without a secret every webhook is refused (401); returns still settle by retrieving the session.
- **Flow**: `POST /v1/checkout/sessions` (`mode=payment`, `price_data` for the invoice amount, `success_url` = our
  `/pay/return/{token}`, `cancel_url` = the page that started the payment, metadata `payment_id`, `customer` = the
  connection's Stripe customer for our customer). That Stripe customer is created on first use (`POST /v1/customers`,
  email and name, metadata `billing_customer` = our `cus_` id and `payment_gateway` = the connection, idempotency key
  `customer_<pay_ id>`) and stored in the connection's customer mapping; later payments reuse it. Stripe opens a session
  for a deleted customer without an error, so a mapped customer is read first (`GET /v1/customers/{id}`): one deleted
  (or unknown to the key's account) is replaced by a new one, which becomes the mapping. `customer.deleted` drops the
  mapping as well. A session still refused on `customer` is retried once with a new customer and the key
  `<pay_ id>_new`. The return retrieves
  the session with its PaymentIntent; only `payment_status=paid` settles. Webhooks re-fetch the PaymentIntent. An
  expired session cancels the payment (no dunning attempt); a declined Checkout card lets the customer retry inside Stripe.
- **Saved card**: invoices collected automatically add `setup_future_usage=off_session`; the PaymentMethod `pm_...` is
  saved on the customer with this connection and renewals create `off_session` PaymentIntents (`confirm=true`).
  A decline is a failed attempt; "authentication required" fails with `authentication_required`.
- **Cards added at Stripe** (Elements or SetupIntents on the merchant's own site, the Stripe dashboard, Stripe's
  customer portal) and card updater changes are mirrored from the saved-card events: the PaymentMethod (or SetupIntent,
  or setup Checkout Session) is re-fetched, its Stripe customer is mapped through the connection's customer mapping or
  that customer's `metadata[billing_customer]` (fetched from Stripe with the connection's key, our customer looked up in
  the connection's own account and mode). Only `card` methods are mirrored. See
  [payment-methods.md](payment-methods.md#methods-added-at-the-gateway).
- **Setup sessions** (`mode=setup` checkout sessions, capability `setup`): Stripe Checkout `mode=setup` under the mapped
  customer, `payment_method_types[]=card`, `success_url` = our `/c/setup/{token}`, metadata and `setup_intent_data[metadata]`
  `checkout_session` = our `cs_` id, `expires_at` = ours, idempotency key `setup_<cs_ id>`. The return retrieves the
  session with `setup_intent.payment_method`; only `status=complete` with a succeeded `off_session` SetupIntent saves.
- **Amounts**: Stripe's smallest unit equals ours; only currencies where that holds are offered (two-decimal and the
  zero-decimal jpy, krw, vnd, clp). A collected amount or currency that differs from the payment is refunded at Stripe
  and the payment fails with `amount_mismatch`. Minimums follow Stripe's per-currency minimum charge (usd 0.50 ...).
- **Refunds**: `POST /v1/refunds` on the PaymentIntent. The idempotency key is the payment, the amount still
  refundable (pending refunds included), the refund amount and, once a refund failed or was canceled, their count, so
  a retried request never refunds twice, a second refund of the same amount is a new refund and a refund retried after
  a failed one is not answered with the failed one. A refund the gateway creates already failed is recorded as
  `failed` (the API still answers `400 gateway_refund_failed`), so the retry gets the next key. PayPal uses the same key
  as `PayPal-Request-Id`.
- **Refunds made in the Stripe dashboard** are mirrored: the refund events find the payment through the refund's
  `payment_id` metadata (refunds we issued) or the PaymentIntent's (`GET /v1/payment_intents/{id}`); `charge.refunded`
  lists the charge's refunds (`GET /v1/refunds?charge=&limit=100`). Each goes through `RefundRecorder` keyed by the
  Stripe refund id (`re_...`): a refund we issued is matched by that reference, a status change of a pending refund
  updates its row, and a refund beyond the refundable amount is logged (`Gateway refund not mirrored.`), not recorded.
  The same rules hold for PayPal: a refund of a payment that never succeeded here (a mismatch the driver refunded
  itself) changes nothing, and one of a payment still open answers `409 payment_not_settled` without a ledger row, so
  the gateway resends it after the payment settled. A succeeded refund that the gateway later reports `failed` or
  `canceled` is reversed under the same locks as a status change: the refund takes that status, its amount leaves
  `refunded_amount` and is refundable again, `refund.updated` (and `refund.failed`) are sent, and a payment whose money
  billing never kept gets `requires_refund_at` and `payment.requires_refund` again; an issued credit note naming the
  refund turns that share into customer balance credit (see [Credit notes](#reversed-refunds-and-credit-notes)).
  Repeats change nothing; a failed refund never becomes succeeded again. Because the gateway is the source of truth
  (`refund_webhooks`) for the refunds it issued or reported (`issued_via` `gateway` for refunds issued through
  `POST /v1/payments/{id}/refunds` without a reference, `mirrored` for ones recorded from its webhooks, including one
  recorded by hand under the gateway's refund id once a webhook reports it), `POST /v1/payments/{id}/refunds/{re}` and
  the dashboard cannot change their status by hand, pending ones included (`400 refund_managed_by_gateway`). A refund
  the merchant recorded under its own reference (`issued_via` `recorded`) never gets a webhook and stays the
  merchant's to settle or reverse.

## PayPal (`paypal`)

International checkout through PayPal Orders v2 (`app/Billing/Payments/Gateways/Drivers/PaypalDriver.php`).
Capabilities: `redirect`, `return_verify`, `webhook`, `off_session` (only with the `vault` option), `refunds`,
`refund_webhooks`. Without `vault` a connection works as before: renewals of `charge_automatically` subscriptions stay
open and the customer is asked to pay, as with any redirect-only gateway.

- **Credentials** (REST app in the PayPal developer dashboard, one connection per mode): `client_id`, `client_secret`
  and, optional but needed for webhooks, `webhook_id`. A test-mode connection talks to `api-m.sandbox.paypal.com`
  with the sandbox app's credentials, a live one to `api-m.paypal.com`. Optional `vault` (not secret): `on` (also
  `true`, `yes`, `1`) turns on saved PayPal accounts for renewals; set it only once PayPal has enabled Vault ("Save
  payment methods") for the REST app, as orders asking to vault are refused otherwise. Empty = checkout only.
- **Webhook (automatic)**: a connection created without `webhook_id` creates the webhook in the REST app
  (`POST /v1/notifications/webhooks`, all events of `PaypalDriver::WEBHOOK_EVENTS`, `VAULT.PAYMENT-TOKEN.CREATED` and
  `VAULT.PAYMENT-TOKEN.DELETED` included; connections registered before `CREATED` was added must use "Register webhook"
  again) and stores its id as `webhook_id`. PayPal refuses a second webhook for one URL, so one already at the URL is
  deleted first. See [Webhook registration](#webhook-registration).
- **Register at PayPal by hand**: a webhook pointing at the connection's `webhook_url` (`/webhooks/gateways/pgw_...`, shown in
  Settings > Payment gateways), events `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`, `PAYMENT.CAPTURE.PENDING`,
  and for refunds made at PayPal `PAYMENT.CAPTURE.REFUNDED` and `PAYMENT.CAPTURE.REVERSED`; with `vault`, also
  `VAULT.PAYMENT-TOKEN.CREATED` and `VAULT.PAYMENT-TOKEN.DELETED`. Put the webhook's ID in `webhook_id`.
  No return URL is registered: it is sent with every order.
- **Flow**: create order (`intent CAPTURE`, `PayPal-Request-Id` = the `pay_` id) -> customer approves at PayPal ->
  PayPal returns to `/pay/return/{token}?token=<order id>` -> we capture server-side. `COMPLETED` pays the invoice;
  an already captured order is read back, a declined instrument fails the attempt, a voided order cancels.
  A customer who clicks "Cancel and return" goes to the page that started the payment and the payment stays open.
- **Saved PayPal account (vault)**: with `vault` on, orders for invoices collected automatically
  (`charge_automatically`) add `payment_source.paypal.attributes.vault` = `{store_in_vault: ON_SUCCESS, usage_type:
  MERCHANT, customer_type: CONSUMER}` (send_invoice invoices never do, as Stripe's `setup_future_usage`). When the
  capture (or the order read by reconciliation) reports `payment_source.paypal.attributes.vault.status` `VAULTED`, its
  `id` is saved through the same path as Stripe cards: a payment method `type` `external`, `provider` `paypal`,
  `payment_gateway` = the connection, `provider_reference` = the vault id, `billing_details` name and email of the payer,
  made the customer's (and the subscription's) default when none is set. PayPal's customer id
  (`vault.customer.id`) is kept on the payment as `provider_details.paypal_customer_id` and stored in the connection's
  customer mapping, also while the vault is still `APPROVED`.
- **Token created** (`VAULT.PAYMENT-TOKEN.CREATED`): the token is re-read (`GET /v3/vault/payment-tokens/{id}`) and a
  PayPal-account token (`payment_source.paypal`) of a PayPal customer the mapping knows is attached to that customer
  (`origin` `gateway`, default when they have none). This saves a vault that was still `APPROVED` at capture, and
  PayPal accounts the merchant vaulted for that PayPal customer elsewhere. Card tokens and unknown PayPal customers are
  ignored (PayPal has no customer metadata to map them by).
- **Renewals and dunning retries** (`off_session`): `POST /v2/checkout/orders` with `intent CAPTURE`, the invoice amount,
  `custom_id` = the `pay_` id, `payment_source.paypal.vault_id` = the saved token and `PayPal-Request-Id` = the `pay_`
  id. A `COMPLETED` capture in the answer pays the invoice (amount checked and refunded on a mismatch, as on a return);
  an `APPROVED` order is captured with the same key; a `PENDING` capture leaves the payment pending for the webhook or
  reconciliation. A decline (`422` `INSTRUMENT_DECLINED`, `TRANSACTION_REFUSED`, `PAYER_CANNOT_PAY`,
  `PAYEE_ACCOUNT_RESTRICTED`) fails the attempt with that issue as `failure_code` and dunning continues; a payer who must
  act again (`PAYER_ACTION_REQUIRED`, as a `422` issue or as the order status) fails with `authentication_required`
  (not retryable in `invoice.payment_requested`), and the customer pays on the hosted invoice. A 5xx is a
  `provider_error`. Charges are only tried while the connection has `vault` on and the method belongs to it, in its
  own mode.
- **Token deleted** (`VAULT.PAYMENT-TOKEN.DELETED`, signature-verified like every event): the payment method of this
  connection with that vault id is detached (`payment_method.detached`, defaults cleared); a repeat or a token of
  another connection changes nothing. Later renewals wait for the customer or the merchant's report.
- **Amounts** are exact decimal strings. `JPY` is sent without decimals; `HUF` and `TWD` are whole units only, so an
  amount with a fractional part is refused (`amount_not_supported`). A capture that differs from the payment is
  refunded at once and fails the attempt (`amount_mismatch`), also when it arrives by webhook. If PayPal refuses that
  refund, nothing is decided: the payment stays open and the customer's reload (or PayPal's webhook retry) repeats
  the same idempotent refund.
- **Currencies**: AUD BRL CAD CHF CNY CZK DKK EUR GBP HKD HUF ILS JPY MXN MYR NOK NZD PHP PLN SEK SGD THB TWD USD.
- **Refunds**: `POST /v1/payments/{id}/refunds` without a reference refunds the order's capture (partial amounts
  allowed, PayPal's 180-day window applies). Refunds made in the PayPal dashboard are mirrored from
  `PAYMENT.CAPTURE.REFUNDED` (register that event, and `PAYMENT.CAPTURE.REVERSED` for chargebacks): the order comes
  from the event or from the capture behind its `up` link (`GET /v2/payments/captures/{id}`), and the PayPal refund id
  is the reference, so a refund we issued or a later status change is never recorded twice. A reversal is recorded as a
  succeeded refund. A completed refund reported again with status `FAILED` or `CANCELLED` is reversed as for Stripe.
- **Webhook verification** posts the exact received body to `/v1/notifications/verify-webhook-signature`; the OAuth
  token is cached encrypted per credentials and mode and refreshed on a 401.

## Before going live: sandbox checks per gateway

The drivers were written from the gateways' public documentation and open-source clients and are tested only
against faked responses (`Http::fake`). Before a merchant takes real money through one, run its flow once in the
gateway's sandbox (or with a test terminal) with real credentials and confirm:

- **Zarinpal**: the v4 request accepts `currency` `IRR`/`IRT` and verify uses the same unit; the callback arrives as
  GET `?Authority=&Status=OK|NOK` with that casing; verify returns `100`, then `101` on a repeat; a canceled payment
  verifies to an error code without side effects; the error HTTP status and body shape (`errors.code`); the minimum
  amount; whether the callback domain must match the one registered in the panel; that `inquiry.json`
  (`merchant_id`, `authority`) answers `data.status` `IN_BANK` while the customer is still paying and `PAID` /
  `VERIFIED` after (reconciliation verifies only then; if the endpoint differs, reconciliation decides nothing for
  Zarinpal and only the cut-off cancels); how long before Zarinpal reverses an unverified payment (reconciliation must reach it
  first).
  **Verified on `sandbox.zarinpal.com` (2026-11-09, local app, random UUID merchant id, 500,000 IRR):** request with
  `currency` `IRR` (code `100`, authority `S000…`), the StartPay page showing 500,000 rials, the GET return with
  `Authority` and `Status=OK|NOK`, a successful verify (invoice paid once, `ref_id` kept in `provider_details`), a
  cancel (`NOK`: payment `canceled`, invoice open, no attempt counted), and `inquiry.json` answering `IN_BANK` for
  unpaid or canceled authorities and `VERIFIED` once verified. Reconciliation of a lost return (server down while the
  bank sent the customer back) settled the payment through inquiry then verify, and the late return afterwards
  changed nothing (one payment, one ledger row, one `invoice.paid`); inquiry therefore answered `PAID` or `VERIFIED`
  for the paid but unverified authority (which of the two was not recorded). Still unchecked: `101` on a repeated
  verify, `IRT`, the reversal window, and the production host with a real merchant id.
- **Zarinpal refunds**: the GraphQL endpoint (`next.zarinpal.com/api/v4/graphql/`) and whether a sandbox exists
  (`ZarinpalDriver::SANDBOX_GRAPHQL` is a placeholder); the bearer access token and the panel scope it needs; what
  `session_id` is (the driver sends the verify `ref_id`; if it is another id, for example from the `Session` query,
  change that one line); the enum types `InstantPayoutActionTypeEnum` / `RefundReasonEnum` and their values; the
  `timeline.refund_status` values (the driver maps DONE/SUCCESS/SUCCEEDED/COMPLETED/PAID to succeeded,
  FAILED/REJECTED/CANCELED to failed, anything else to pending); the 20,000 IRR minimum and that amounts are rials;
  what a repeated identical request does (no idempotency key).
- **SEP (Saman)**: the test host (`SepDriver::TEST_BASE` is a placeholder); token request field casing and that
  `TerminalId` may be an integer; the `/OnlinePG/OnlinePG` form (is `GetMethod` needed?); the POST-back fields and
  values (`State`, `Status` 1 = canceled, 2 = ok, `RefNum`, `ResNum`); `VerifyTransaction` result codes (0 = ok, 2 =
  already verified) and `VerifyInfo.OrginalAmount`; that `ReverseTransaction` works within the reversal window; that
  `ResNum` accepts a `pay_` id; whether a terminal password or signing is needed; how long before SEP reverses an
  unverified transaction; the post-back field names `TraceNo` and `Rrn` and the verify fields `VerifyInfo.StraceNo`
  and `VerifyInfo.RRN`; whether code 2 carries `VerifyInfo` with the order (`ResNum`), or SEP offers an inquiry call,
  so that a verify whose answer was lost can be confirmed automatically.
- **Mellat (Behpardakht)**: the test host (`MellatDriver::TEST_BASE` is a placeholder); that the hand-built SOAP
  envelope (namespace `http://interfaces.core.sw.bps.com/`, empty `SOAPAction`) is accepted; `orderId` up to 19 digits
  and `localTime` as `His`; the `additionalData` length; the POST-back fields (`RefId`, `ResCode`, `SaleOrderId`,
  `SaleReferenceId`, `FinalAmount`), and whether `FinalAmount` is always present and equals the requested amount
  (a bank-side discount would make the driver reverse a good payment); codes 17, 43, 45, 48; that `bpReversalRequest`
  works after verify and before settle; how long before an unverified sale is reversed; whether `bpInquiryRequest`
  should replace repeating verify after a lost answer.
- **Parsian (PEC)**: the test host (`ParsianDriver::TEST_BASE`); the SOAP namespaces and `SOAPAction` per service
  (`https://pec.Shaparak.ir/NewIPGServices/` + `Sale/SaleService`, `Confirm/ConfirmService`,
  `Reversal/ReversalService`) and the reversal path (`/NewIPGServices/Reverse/ReversalService.asmx`); the redirect
  `?Token=` casing; the POST-back field names and casing (`status` lowercase, `Token`, `OrderId`, `RRN`, `Amount` with
  or without commas, `STraceNo`) and that `Amount` is the charged amount; codes `-138` (cancel), `-1533` (already
  confirmed), `-102` / `-1551` (reversal); whether `ConfirmPaymentWithAmount` should replace the posted-amount check.
- **Pasargad (PEP)**: the test host (`PasargadDriver::TEST_BASE`); the getToken response field (`token`) and its
  lifetime; the purchase fields and the `invoiceDate` format; that `data.url` is on `pep.shaparak.ir`; the callback
  method and fields (`invoiceId`, the `status` values, `referenceNumber`, `trackId`); the confirm response
  (`data.amount`) and the "already confirmed" code (driver: `13029`); the inquiry `data.status` values (driver: `0` =
  paid) and `amount`; the reverse path `/api/payment/reverse-transactions` and its time window.
- **Stripe**: Checkout Session create with API version `2024-06-20` and these fields, two-level `expand`, the
  `success_url` round trip; webhook signature with the endpoint secret; `setup_future_usage` saving a `pm_` that a
  later `off_session` PaymentIntent can charge; a decline and `authentication_required` answered with HTTP 402;
  refunds and their idempotency; `GET /v1/payment_intents/{id}` with `expand[]=payment_method` for a processing
  renewal charge (`requires_payment_method` after a late failure); that `charge.refunded` / `refund.created` /
  `refund.updated` fire for dashboard refunds with the fields the driver reads (`id`, `amount`, `currency`, `status`,
  `payment_intent`); that Adaptive Pricing (local-currency presentment) is off on the account, otherwise
  the collected currency differs from the invoice and the driver refunds it as a mismatch.
  **Verified in Stripe test mode (2026-11-09, local app, card 4242):** Checkout Session create and the `success_url`
  return verified server-side (a `send_invoice` invoice paid once, amount and currency matched, events once);
  `setup_future_usage` on a `charge_automatically` invoice saved the card as a `pm_` method linked to the connection
  and made it the customer's default; an `off_session` PaymentIntent charged it for the next invoice (`pi_...`,
  succeeded, invoice paid); a partial refund through `/v1/refunds` succeeded (`issued_via` `gateway`). Declines and
  3-D Secure: a Checkout decline (`4000 0000 0000 0002`) stays on Stripe's page and leaves our payment
  `requires_action` with no attempt counted, and a retry with another card on the same session pays the invoice;
  a Checkout payment with `4000 0025 0000 3155` passed the 3-D Secure challenge, paid the invoice and saved the card;
  off-session, `pm_card_chargeCustomerFail` failed with `card_declined` and `pm_card_authenticationRequired` with
  `authentication_required` (HTTP 402 with `error.payment_intent`), each counting one attempt, storing Stripe's
  message in `last_payment_error` and sending `invoice.payment_failed`.
  **Verified in Stripe test mode (2026-11-13, local app behind a public https tunnel):** automatic webhook registration
  (endpoint with our URL, API version `2024-06-20`, metadata `payment_gateway`, all events of `WEBHOOK_EVENTS`; signing
  secret stored, deliveries verified and recorded); Checkout under a Stripe customer we create (`customer`, metadata
  `billing_customer`, mapping stored), card 4242 paid the invoice and was saved (`origin` `checkout`) as the
  subscription's default; Checkout `mode=setup` saved card 5555...4444 (`origin` `setup`, session `complete`); a card
  attached directly at Stripe (`pm_card_amex`) appeared on our customer through `payment_method.attached` (`origin`
  `gateway`) and its detach at Stripe detached it here; a refund issued through `POST /v1/payments/{id}/refunds`
  (`issued_via` `gateway`) and one made at Stripe (`mirrored`) both counted once; an off-session charge succeeded and
  `pm_card_chargeCustomerFail` failed with `card_declined`, leaving the invoice open; `customer.deleted` dropped the
  mapping. Stripe accepted a Checkout Session for a deleted customer without an error, which led to the customer check
  above. Still unchecked: Adaptive Pricing.
- **PayPal**: OAuth token and `expires_in`; order create with `payment_source.paypal.experience_context` returning a
  `payer-action` link; the return `?token=<order id>`; capture idempotency with `PayPal-Request-Id` and the 422 issue
  names (`ORDER_ALREADY_CAPTURED`, `INSTRUMENT_DECLINED`, ...); `verify-webhook-signature` with the raw body and the
  webhook id; `custom_id` echoed on captures; whole-unit HUF/TWD; partial and full refunds; `GET` of an order that
  was approved but not captured answers `APPROVED` (and how long it stays capturable), what an expired, never
  approved order answers (a `404` is treated as nothing decided), and how long PayPal keeps a `PayPal-Request-Id`
  (a capture by reconciliation racing the customer's return must not run twice); that `PAYMENT.CAPTURE.REFUNDED` /
  `REVERSED` carry the refund id, `status` and `amount` in `resource` plus an `up` link to the capture (and whether
  `supplementary_data.related_ids.order_id` is present on the capture lookup); which event, if any, PayPal sends when a
  completed refund fails afterwards (the driver only reads `FAILED`/`CANCELLED` refunds from those two events).
  **Vault** (with `vault` on, on a sandbox app with Vault enabled): that an order with
  `payment_source.paypal.attributes.vault` (`store_in_vault ON_SUCCESS`, `usage_type MERCHANT`, `customer_type
  CONSUMER`) together with `experience_context` is accepted, and what an app without Vault answers (the issue name);
  whether `usage_pattern` or other fields are required for recurring merchant-initiated use; that the capture answers
  `payment_source.paypal.attributes.vault` with `id`, `status` `VAULTED` and `customer.id` (or `APPROVED`, which the
  driver does not save), and `email_address` / `name.given_name` / `name.surname`; whether `GET /v2/checkout/orders/{id}`
  shows the same vault after capture (reconciliation saves it only from there); that an order with
  `payment_source.paypal.vault_id` and no `experience_context` is completed in the create call (`status COMPLETED` with
  `purchase_units[0].payments.captures[0]`) or answers `APPROVED` and needs the capture call; the answer for a declined
  funding source (`422` issue names) and for a payer who must approve again (`PAYER_ACTION_REQUIRED` as an issue, or as
  a `201` order status with a `payer-action` link); what an unknown or deleted vault id answers; that the same
  `PayPal-Request-Id` on the create call returns the first order rather than charging twice; that
  `VAULT.PAYMENT-TOKEN.DELETED` carries the vault id in `resource.id` and is sent when the payer removes the merchant in
  their PayPal account and when the token is deleted through `DELETE /v3/vault/payment-tokens/{id}`; whether PayPal returns
  the same vault id when a payer who is already vaulted saves again.

Everywhere: `APP_URL` equals the public host (the signed `/pay/redirect` link and the return URL depend on it), and
the server's outbound IP is allowed by the gateway when it filters by IP (SEP, Mellat, Parsian, Pasargad, often Zarinpal).

## Webhook registration

Drivers with `webhook_registration` (Stripe, PayPal) create their webhook at the gateway, so the merchant only enters
the API credentials. `PaymentGatewayService::registerWebhook()` runs:

- after `create` when the driver's `fromRegistration` credentials (`webhook_secret`, `webhook_id`) are left empty; a
  value typed with the connection means the merchant registered the webhook and nothing is created;
- on `POST /v1/payment_gateways/{id}/register_webhook` and the dashboard's "Register webhook" action (password
  confirmation), to retry or to replace the endpoint;
- after an update that changes other credentials of a connection with a registration (a new key can be another
  gateway account): the endpoint is created with the new credentials, then the old one is deleted with the old ones.

The outcome is stored as `webhook_registration` (`status` `registered` or `failed`, `endpoint` = the gateway's id,
`error`, `updated`); `null` means manual. A failure never fails the create or update: the connection still settles
payments through returns, the reason is stored and shown (dashboard notification and "Webhook" column), and the API
action answers `400 webhook_registration_failed`. Registration needs a public `https` webhook URL (built from the
request host, or `APP_URL` in the console; checked with `WebhookUrlGuard::parse()` in live rules): a local or
plain-http URL fails without calling the gateway. It runs after the database transaction, under a per-connection
cache lock (a second registration of the same connection meanwhile answers 409). Each attempt records
`payment_gateway.updated` and an audit row `payment_gateway.webhook_registered` or
`payment_gateway.webhook_registration_failed`; the stored secret never appears in responses, events or audit entries.

Typing a webhook credential later takes the webhook over: `webhook_registration` becomes `null` and the endpoint the
platform created is deleted. Deleting the connection deletes its endpoint too. Removals are best effort: a failure is
logged (connection, endpoint id, exception class) and never blocks the change.

## Management rules

- One default per mode: the connections that lose `is_default` get their own `payment_gateway.updated` event and audit entry.
- Deleting the default connection makes the only other active connection of that mode (with an installed driver) the
  default, with `payment_gateway.updated` (`previous_attributes.is_default` false) and an audit entry; when several or
  none remain, there is no default (payments then need the customer's choice or `payment_gateway`).
- A dashboard credentials change writes one audit row, `payment_gateway.credentials_updated` (fields changed and
  removed, never values); the event is still `payment_gateway.updated`.
- The dashboard removes an optional credential with the "Remove these optional credentials" list of the credentials
  action (password confirmation, audit `removed`); the API does it with an empty value.
- Updating a payment link so that sessions take a payment right away (removing the trial), changing its currency or
  activating it again answers `400 payment_gateway_unavailable` when no gateway can collect, as creation does.
- Dashboard edits are audited like API ones; a connection whose driver is no longer installed is listed as "Driver not
  installed" and can only be deleted.

## Known gaps

- Reconciliation only helps within the gateway's own window: Iranian gateways reverse unverified payments after a
  while (SEP about 30 minutes), and the first lookup comes 5 to 15 minutes after the payment started. A SEP verify
  that reached the bank but whose answer was lost is "already verified" (code 2) afterwards and is not settled
  automatically: after 48 hours the payment is `abandoned`; find it in the SEP panel by `ResNum` (the `pay_` id) or
  `ref_num` and report the money with `POST /v1/invoices/{id}/pay`.
- Payments of an invoice that was paid or voided meanwhile by other money are canceled and not looked up (nothing is
  captured for them); one the gateway settled by itself (Stripe) is only noticed through its webhook
  (`payment.requires_refund`). When the merchant reported that money itself with the gateway's own reference
  (`POST /v1/invoices/{id}/pay` or the dashboard "Mark paid" with `payment_reference` = the payment's
  `provider_reference`), the payment is not canceled when the invoice is paid: its return, webhook or a lookup settles
  it as the same money (as `markPaid` does): no second ledger row, no `requires_refund_at`, no `payment.requires_refund`,
  and its refunds count in revenue. A lookup that never confirms it within 48 hours still abandons it (the merchant's
  report stays). A report under any other reference still flags it.
- Same money is recognised by reference, and its amount is checked: when the reports under the payment's reference
  (plus what a settling report credited to the customer balance as overpaid) are less than the gateway collected, the
  difference is flagged (`requires_refund_at`, `payment.requires_refund`, `provider_details.over_collected_amount`) and
  cleared once refunds reach it; equal amounts stay unflagged. The difference is not applied to the invoice (an invoice
  left open by a partial report stays open). Revenue leaves out refunds of that payment up to that amount (the first
  ones by time), since that money never reached the ledger.
- Refunds made in the dashboard of Zarinpal or a Shaparak bank are not mirrored (no webhook); record them with a
  reference. Zarinpal refunds issued through the API stay `pending` until the merchant settles them by hand, and
  carry no idempotency key (check the Zarinpal panel after a timeout before retrying).
- Mellat and Parsian verify without returning an amount: the amount check uses the amount the bank posted back with
  the customer, so a missing posted amount is accepted as the requested one (the RefId or token is bound to it).
- PayPal vault: a vault PayPal reports `VAULTED` in the capture (or in the order read by reconciliation) is saved at
  once; one still `APPROVED` is saved when `VAULT.PAYMENT-TOKEN.CREATED` arrives (the capture mapped its PayPal
  customer). A payment settled first by the `PAYMENT.CAPTURE.COMPLETED` webhook (its resource is the capture, without
  the vault or the PayPal customer) saves nothing and maps nothing, so the next renewal asks the customer to pay. Detaching a PayPal method here (API, dashboard, portal) does not delete the token at
  PayPal; if PayPal hands the same vault id back on a later checkout, the detached method is not attached again.
  Turning `vault` off stops renewal charges at once but keeps the saved methods (they are charged again once it is on).
  A charge whose answer is lost (timeout) fails as `provider_error`; the next dunning attempt is a new payment with a new
  `PayPal-Request-Id`, so check the PayPal activity before reporting such a payment by hand.
- A Stripe or PayPal refund that was also recorded by hand with another reference (`POST /v1/payments/{id}/refunds`
  with your own `reference`, or the dashboard "Record refund") is mirrored again under the gateway's id: use the
  gateway refund id (`re_...`, the PayPal refund id) as the reference, or let the webhook record it. `charge.refunded`
  lists every refund of the charge, including ones made before this release.
- Manual status changes (`POST /v1/payments/{id}/refunds/{re}`, the dashboard "Update pending refund" and "Reverse
  refund", the reversal with password confirmation and audit entry `payment.refund_reversed`) apply to every refund the
  merchant recorded (`issued_via` `recorded`) and to every refund of a gateway that does not report refunds itself
  (Zarinpal, SEP, the platform provider, a payment with no connection). Refunds Stripe or PayPal issued or reported
  (`gateway`, `mirrored`) change only from their webhooks (`400 refund_managed_by_gateway`).
- `issued_via` was backfilled when the column was added: a refund of a Stripe connection payment whose reference looks
  like a Stripe refund id (`re_...`, `pyr_...`) or of a PayPal one with a 17-character PayPal refund id became
  `gateway` (issued and mirrored refunds were not told apart before), every other refund `recorded`. A merchant
  reference that happens to have that shape is treated as the gateway's.
- A reversed refund never becomes succeeded again; refund the customer anew with a new refund.
- A reversal is refused as a whole when a credit note naming the refund cannot credit the customer balance (a balance
  already in another currency: `currency_mismatch`); a webhook reversal is then logged (`Gateway refund not mirrored.`).
- For an unkept mismatch, `refunded_amount` and the refunds are in the currency the gateway collected
  (`provider_details.reported_currency`), which may differ from the payment's `currency`. Their refunds are left out of
  revenue (that money was never revenue), as are refunds of a succeeded payment that arrived for an already paid or
  void invoice under another reference (see [reports.md](reports.md#how-the-numbers-are-defined)).
- `requires_refund_at` was backfilled from the `payment.requires_refund` events still stored when the column was added
  (events are pruned after 30 days): older payments of that kind are not flagged.

### Reversed refunds and credit notes

A credit note's `refunds[]` entry names a refund (its `re_` id or its `reference`), checked at creation: a pending or
succeeded refund of money paid on that invoice, never claimed beyond its amount by the issued notes of the invoice
([api.md](../api.md#credit-notes)). When that refund is reversed (or a named pending refund ends failed or canceled),
the money is with the merchant but the credit note still says the customer is owed it. Stripe keeps the credit
note unchanged and leaves the merchant to make it good; here the reversal does it in the same transaction: each entry
naming the refund (issued credit notes of the same invoice) gets `status` `reversed`, its amount moves to the note's
`credit_amount` and is credited to the customer balance (`customer_balance_transaction` type `credit_note`, the note's
`customer_balance_transaction` is set when it had none) and `credit_note.updated` is sent with `previous_attributes`
`credit_amount` and `refunds`. Voiding is not possible after payment (as on Stripe) and would drop what the customer
is owed; unlinking alone would leave the note's allocation short of its `post_payment_amount`. Moving the share to
balance credit is the option that keeps every figure consistent: the note's `total` and `post_payment_amount` and the
invoice (`amount_paid`, `amount_remaining`, `post_payment_credit_notes_amount`) are unchanged, and the customer balance
now holds what is still owed. Revenue reports treat that share like any balance credit
([reports.md](reports.md#customer-balance-credit-counts-once)): neither the reversed refund nor the note's share reduce
revenue any more, and it reduces revenue once, when a later invoice consumes the balance. To return that money later
as a real refund, record the new refund and debit the balance by the same amount
(`POST /v1/customers/{id}/balance_transactions`); revenue reports count that new refund once, as a refund, because
balance adjustments are not part of them.
