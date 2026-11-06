# Payment gateways: many drivers, none required

Owner requirements (2026-11-06):

1. Several payment gateways must be supported side by side: Iranian ones (Zarinpal, Shaparak bank gateways such as
   Saman/SEP) and international ones (Stripe, PayPal). Gateways that are not written yet must be addable later as a
   driver class, without touching billing.
2. Billing must never depend on a gateway. With no active gateway, subscriptions, invoices, renewals, grace, dunning,
   `past_due`, credit notes and every report keep working on merchant payment reports
   (`POST /v1/invoices/{id}/pay|payment_failed`, dashboard "mark paid"). Nothing errors, retries or logs noise
   because a gateway is missing.

## Concepts

- **Driver** (code). A class implementing `App\Billing\Payments\Gateways\GatewayDriver`, registered by key in
  `config('billing.payments.drivers')` (`zarinpal => ZarinpalDriver::class`, ...). Adding a gateway = one class + one
  config line + tests. A driver describes itself with a `GatewayDefinition`:
  key, label, credential fields (name, label, secret or not, required), supported currencies (null = any),
  minimum amount per currency, and capabilities: `redirect` (GET url or POST form), `return_verify` (the customer comes
  back to us and we verify server-to-server, as Zarinpal and Shaparak banks do), `webhook` (the gateway calls us,
  signature scheme owned by the driver, as Stripe and PayPal do), `off_session` (charge a saved token without the
  customer), `refunds` (issue a refund through the gateway; otherwise refunds are only recorded).
- **Gateway connection** (data). Model `PaymentGateway`, id `pgw_`, `BelongsToAccount`, per `livemode`: `driver`,
  `name`, `credentials` (encrypted array, write-only in API and dashboard: only a masked hint is ever shown),
  `active`, `currencies` (optional subset of the driver's), `is_default`, `metadata`. Each account connects its own
  merchant credentials (multi-tenant); a test-mode connection can only settle test payments.
- **Platform gateway** (back-compat). The existing env-configured `external` provider (and `fake` outside production)
  keeps working exactly as today through `/webhooks/payments/{provider}`; it is used only when the account has no
  active connection that can collect the invoice, and only when its endpoint is configured.

## Selection (`GatewayResolver`)

For an invoice (account, mode, currency, amount): an explicit `payment_gateway` id (API) must be active and support
the currency and amount, else 400. Otherwise candidates are the active connections supporting the currency and
amount; the default one wins, else the only one. On hosted pages with several candidates the customer chooses.
No candidate (and no configured platform gateway) = **no gateway**, a normal state, not an error.

## Flows

1. **Start** (customer present: hosted invoice, checkout, portal, payment link, `POST /v1/payments`):
   `createPayment()` returns a `PaymentResult` with a redirect: `url` + `method` (`GET` or `POST`) + `fields`.
   Hosted pages render a POST redirect as an auto-submitting form (Shaparak banks need it).
2. **Return** (`return_verify`): the customer comes back to `/pay/return/{token}` (GET or POST) where `token` is an
   unguessable, payment-bound value stored on the payment (never the `pay_` id). `verifyReturn()` must confirm the
   result server-to-server with the gateway (Zarinpal `verify`, SEP `verifyTransaction`); query or form values from
   the browser are never trusted on their own. Verification is idempotent: a second return for a settled payment
   only redirects. Then the customer is sent to the session/invoice `return_url` with the outcome.
3. **Webhook** (`webhook`): `POST /webhooks/gateways/{pgw_id}`. `verifyWebhook()` authenticates with the driver's
   scheme and the connection's credentials (Stripe-Signature, PayPal verify-webhook-signature) and maps the event to a
   `PaymentResult` (or ignores it). Replays are stopped by the existing callback ledger (gateway event id).
4. **Settle**: every path ends in `PaymentService` settle logic: reported amount and currency must equal the payment's
   (mismatch blocks the payment and is flagged), the invoice is paid once, events fire once, row locks as today.
5. **Off-session** (`off_session`): renewals/dunning retries charge the saved method through the connection that
   tokenized it (`payment_methods.payment_gateway_id`). Without a capable connection the invoice simply waits for
   merchant reports, as today.
6. **Refunds**: with `refunds` capability `POST /v1/payments/{id}/refunds` can issue the refund at the gateway;
   otherwise the existing "record a refund you issued" behaviour stays.

## No gateway (must be explicit and tested)

- Engine, renewals, grace (24 h), payment requests every 6 h, dunning, `past_due`, cancel: unchanged, no driver call.
- Hosted invoice page and portal: no pay button; the invoice, amount and "pay through the merchant" note are shown.
- `POST /v1/payments` and an explicit `payment_gateway`: 400 `payment_gateway_unavailable` with a clear message.
- Checkout sessions and payment links that need an immediate payment: refused at creation with the same 400 (a session
  with nothing to pay now, such as a trial without payment method collection, is allowed).
- Dashboard: a notice that payments must be reported through the API or "mark paid".

## Management

- API `/v1/payment_gateways` (scope `payment_gateways`): list, create, retrieve, update, delete (refused while
  payments are in flight), `GET /v1/payment_gateways/drivers` (definitions). Credentials are write-only.
- Dashboard settings page "Payment gateways" (owner/admin, password confirmation for credential changes, audit log),
  showing the webhook URL and the return URL to register at the gateway.
- Events `payment_gateway.created|updated|deleted` (credentials never in payloads).

## Security rules

Credentials encrypted with `APP_KEY`; never logged, never in events, never returned. Gateway API base URLs are fixed by
the driver (sandbox vs production chosen by `livemode`), never merchant-supplied. Return tokens are single-purpose and
unguessable; return and webhook routes are throttled. Amounts are sent in the gateway's unit (Zarinpal accepts IRR or
IRT; we store IRR/IRT as zero-decimal) with exact integer conversion; a currency the driver cannot collect is never
sent.
