# Integration guide: billing with your own payment system

This platform runs your subscriptions (catalog, invoices, renewals, dunning) but **never moves money**. When an
invoice needs paying it sends you a signed `invoice.payment_requested` webhook. You charge the customer with your own
processor, then report the result back through the API. This guide walks through that loop from start to finish.

Reference material: [openapi.yaml](openapi.yaml) (machine-readable spec), [api.md](api.md) (every endpoint),
[webhooks.md](webhooks.md) (event catalog, retries, security).

```
 your app                      billing platform                     your payment system
    | 1. create customer/sub  ->  |                                        |
    |                             |-- 2. invoice.payment_requested ------> | (your webhook handler)
    |                             |                                        |-- 3. charge the card
    | <------------------------------------------------- charge result ----|
    | 4. POST /v1/invoices/{id}/pay  (or /payment_failed)  ->  |           |
    |                             |-- invoice.paid, subscription active -> |
```

## 0. Basics

- **Base URL** `https://<host>/v1`. Send the key as `Authorization: Bearer sk_test_...` (or `curl -u sk_test_...:`).
  `sk_test_`/`rk_test_` keys work on test data, `sk_live_`/`rk_live_` on live data. The two never mix.
- **Bodies** can be form-encoded (`items[0][price]=price_...`, `metadata[k]=v`) or JSON. Updates are `POST /v1/<resource>/{id}`.
- **Amounts** are integers in minor units (`2900` = $29.00). Timestamps are unix seconds.
- **Errors** look like `{"error": {"type", "code", "message", "param"}}`. A `409` means the object's state does not
  allow the action. Retry on `429` (read `Retry-After`) and on `5xx`.
- Send an **`Idempotency-Key`** on every POST/DELETE (see [step 8](#8-idempotency-and-retries)).

## 1. Register a webhook endpoint

```bash
curl https://<host>/v1/webhook_endpoints -u sk_test_xxx: \
  -d url=https://example.com/billing/webhooks \
  -d "enabled_events[]=invoice.*" \
  -d "enabled_events[]=customer.subscription.*"
```

Store the `secret` (`whsec_...`) from the response. It is shown only now, on `rotate_secret`, and when you change the URL.
Live endpoints must be public `https` URLs. For local development, set `BILLING_WEBHOOK_ALLOW_PRIVATE=true` on the
platform so test-mode endpoints can point at `http://localhost`.

## 2. Create the customer, product and price

```bash
# Customer: put your own user id in external_id so you can find it again (GET /v1/customers?external_id=...)
curl https://<host>/v1/customers -u sk_test_xxx: \
  -H "Idempotency-Key: customer-user-4711" \
  -d email=jane@example.com -d name="Jane Doe" -d external_id=user-4711

# Product and a monthly price
curl https://<host>/v1/products -u sk_test_xxx: -d name="Pro plan"
curl https://<host>/v1/prices -u sk_test_xxx: \
  -d product=prod_... -d currency=usd -d unit_amount=2900 \
  -d "recurring[interval]=month" -d lookup_key=pro_monthly
```

## 3. Create the subscription

```bash
curl https://<host>/v1/subscriptions -u sk_test_xxx: \
  -H "Idempotency-Key: sub-user-4711-pro" \
  -d customer=cus_... -d "items[0][price]=price_..." -d "items[0][quantity]=1"
```

What happens next depends on `payment_behavior`:

| `payment_behavior` | Subscription status | First invoice |
|---|---|---|
| `default_incomplete` (default) | `incomplete` until you report the first invoice paid; `incomplete_expired` (invoice voided) if unpaid after `incomplete_expiry_hours` (default 23) | finalized right away; `invoice.payment_requested` with `payment_request.phase = "incomplete"` |
| `allow_incomplete` | `active` immediately | follows the normal renewal rules (grace window, then dunning) |

With `trial_period_days` or `trial_end` the subscription starts `trialing` with a $0 invoice, and the first paid invoice
comes at trial end. `customer.subscription.trial_will_end` fires three days before.

`latest_invoice` on the subscription is the invoice to pay (`expand[]=latest_invoice` returns the full object).

## 4. Handle `invoice.payment_requested`

This event means "charge this invoice now". It is sent when an invoice is finalized (first invoice, every renewal)
and again every `payment_request_interval_hours` (default 6) while the invoice stays open. Each repeat is a new event
with a higher `payment_request.attempt`.

```json
{
  "id": "evt_01hx...",
  "type": "invoice.payment_requested",
  "data": {"object": {
    "id": "in_01hx...", "object": "invoice", "customer": "cus_01hx...", "subscription": "sub_01hx...",
    "status": "open", "amount_due": 2900, "amount_remaining": 2900, "currency": "usd",
    "payment_request": {
      "attempt": 2, "phase": "grace", "requested_at": 1767312000, "next_request_at": 1767333600,
      "deadline_at": 1767398400, "retryable": true, "last_payment_error": null,
      "amount_due": 2900, "amount_remaining": 2900, "currency": "usd", "dedupe_key": "in_01hx...:2"
    }
  }}
}
```

Your handler should:

1. Verify the signature ([step 6](#6-verify-webhook-signatures)) against the raw body.
2. Skip events whose `id` you already processed (delivery is at-least-once).
3. Queue a charge job keyed by `payment_request.dedupe_key` and answer `2xx` within 10 seconds.
   Do the charge in the job, not in the request.
4. Charge `amount_remaining` in `currency`. If `retryable` is `false`, the last attempt was a hard decline (lost or
   stolen card, closed account, ...): do not retry the same payment method, ask the customer for a new one.
   When `hosted_invoice_url` is set, it is a page where the customer can pay through the platform's payment provider.

## 5. Report the result

**Success**: report it with your processor's charge id.

```bash
curl https://<host>/v1/invoices/in_.../pay -u sk_test_xxx: \
  -H "Idempotency-Key: pay-in_...-2" \
  -d payment_reference=ch_9f2a -d amount=2900
```

- `amount` defaults to `amount_remaining`. A smaller amount is a partial payment; the invoice stays open for the rest.
- `paid_at` (unix) records when you actually collected; it must fall between invoice finalization and now.
- `paid_out_of_band=true` (no `payment_reference` needed) for money received outside your usual flow (bank transfer, cash).
- The invoice becomes `paid` (`invoice.paid`), payment requests stop, and a `past_due`/`unpaid`/`incomplete`
  subscription goes back to `active` once nothing else is overdue.
- Reporting the same `payment_reference` again returns the invoice unchanged, so retries are safe.
- `400 invoice_already_paid` (paid by another reference) or `invoice_not_payable` (voided) means you collected money that
  is no longer owed: refund it in your processor.

**Failure**: report each failed attempt.

```bash
curl https://<host>/v1/invoices/in_.../payment_failed -u sk_test_xxx: \
  -H "Idempotency-Key: fail-in_...-2" \
  -d failure_code=card_declined -d failure_message="Your card was declined."
```

The invoice stays open and the attempt counts toward dunning (`invoice.payment_failed`). The first failure on a renewal
invoice ends its grace window at once: the subscription becomes `past_due` and requests follow the dunning schedule.
Hard-decline codes such as `lost_card`, `stolen_card`, `pickup_card`, `incorrect_number`, `revocation_of_authorization` and
`authentication_required` set `retryable: false` on the next request.

**No report at all** is also handled: after the grace window the subscription becomes `past_due` and requests continue
on the dunning schedule ([step 7](#7-handle-past_due-unpaid-and-canceled)).

## 6. Verify webhook signatures

Every delivery is a `POST` with `Content-Type: application/json` and these headers:

| Header | Value |
|---|---|
| `Billing-Signature` | `t=<unix>,v1=<hex>` and, during a secret rotation, a second `,v1=<hex>` |
| `Billing-Event-Id` | `evt_...` (dedupe key) |
| `Billing-Delivery-Attempt` | `1`, `2`, ... |

`v1` is `hex(HMAC_SHA256(key = whsec_..., message = "<t>.<raw body>"))`. Accept the request when **any** `v1` matches,
compare in constant time, and reject timestamps more than 300 seconds from your clock. Always use the raw body bytes.

### PHP

```php
function billingSignatureValid(string $rawBody, string $header, string $secret, int $tolerance = 300): bool
{
    $timestamp = null;
    $signatures = [];

    foreach (explode(',', $header) as $part) {
        [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($key === 't' && ctype_digit($value)) {
            $timestamp = (int) $value;
        } elseif ($key === 'v1') {
            $signatures[] = $value;
        }
    }

    if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > $tolerance) {
        return false;
    }

    $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

    foreach ($signatures as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}

$raw = file_get_contents('php://input');
if (! billingSignatureValid($raw, $_SERVER['HTTP_BILLING_SIGNATURE'] ?? '', getenv('BILLING_WEBHOOK_SECRET'))) {
    http_response_code(400);
    exit;
}
$event = json_decode($raw, true);
// Laravel: $request->getContent() and $request->header('Billing-Signature', '').
```

### Node.js (Express)

```js
const crypto = require('crypto');
const express = require('express');

function billingSignatureValid(rawBody, header, secret, tolerance = 300) {
  const parts = header.split(',').map((p) => p.trim().split('='));
  const t = Number((parts.find(([k]) => k === 't') || [])[1]);
  const signatures = parts.filter(([k]) => k === 'v1').map(([, v]) => v);
  if (!Number.isInteger(t) || signatures.length === 0) return false;
  if (Math.abs(Math.floor(Date.now() / 1000) - t) > tolerance) return false;

  const expected = crypto.createHmac('sha256', secret).update(`${t}.`).update(rawBody).digest('hex');
  return signatures.some(
    (s) => s.length === expected.length && crypto.timingSafeEqual(Buffer.from(s), Buffer.from(expected)),
  );
}

const app = express();
// express.raw keeps the exact bytes; express.json() would break the signature.
app.post('/billing/webhooks', express.raw({ type: 'application/json' }), async (req, res) => {
  if (!billingSignatureValid(req.body, req.get('Billing-Signature') || '', process.env.BILLING_WEBHOOK_SECRET)) {
    return res.sendStatus(400);
  }
  const event = JSON.parse(req.body.toString('utf8'));
  if (await alreadyProcessed(event.id)) return res.sendStatus(200);

  if (event.type === 'invoice.payment_requested') {
    await queueCharge(event.data.object.payment_request.dedupe_key, event.data.object);
  }
  res.sendStatus(200); // reply 2xx to types you ignore too
});
```

To rotate the secret without downtime, call `POST /v1/webhook_endpoints/{id}/rotate_secret`
(`expire_current_secret_in_hours`, default 24). Both signatures are sent until the old secret expires, so deploy the
new secret any time within that window.

## 7. Handle `past_due`, `unpaid` and `canceled`

Renewal timeline for a `charge_automatically` subscription (all values are per-account billing settings:
`GET/POST /v1/billing_settings`):

1. At `current_period_end` the renewal invoice is created and finalized; `invoice.payment_requested` (phase `grace`) is sent.
2. The subscription stays `active` for `renewal_grace_hours` (default 24) while requests repeat.
3. Still unpaid at the end of the grace window: status `past_due` (`customer.subscription.updated`, `invoice.overdue`).
   Requests continue with phase `dunning` on `dunning_retry_days` (default 1, 3, 5, 7 days after the grace window).
4. After `dunning_max_days` (default 14) the `final_action` applies:
   - `cancel` (default): status `canceled`, `customer.subscription.deleted`.
   - `unpaid`: status `unpaid`; requests stop for all of its open invoices, the subscription keeps its periods but new
     renewal invoices stay drafts until the overdue invoice is paid, voided or marked uncollectible. Then they are
     finalized and requested again (once `pause_collection` ends, if it is set). A subscription paused with
     `POST /pause` is frozen: none of these steps run until it is resumed.
   - `keep_past_due`: stays `past_due`.
   With `mark_uncollectible=true` the invoice is also marked `uncollectible` (`invoice.marked_uncollectible`); it can still be paid.
5. A `/pay` report (or `/void` or `/mark_uncollectible` on the overdue invoice) at any point before cancellation returns
   the subscription to `active` when nothing else is overdue.

Suggested access policy, driven by `customer.subscription.updated` (compare `data.object.status` with
`data.previous_attributes.status`) and `customer.subscription.deleted`:

| Status | Meaning | Typical action |
|---|---|---|
| `trialing`, `active` | in good standing (an `active` subscription may be inside its grace window) | full access |
| `incomplete` | first invoice not paid yet | no access yet; charge the first invoice |
| `past_due` | renewal unpaid after grace, dunning running | keep access, show a "update your payment method" banner, email the customer |
| `unpaid` | dunning ended, `final_action=unpaid` | restrict access until the open invoice is paid |
| `paused` | collection paused via API | per your policy |
| `canceled`, `incomplete_expired` | ended | revoke access |

`POST /v1/invoices/{id}/request_payment` re-sends a payment request right away (for example after the customer adds a
new card), without changing the schedule.

## 8. Idempotency and retries

- **API requests.** Send `Idempotency-Key: <1-255 chars>` on every POST/DELETE. The first successful response is stored
  for 24 hours and replayed for the same key (`Idempotent-Replayed: true`). The same key with different parameters is
  `400 idempotency_error`; a key whose first request is still running is `409 idempotency_key_in_use` (retry shortly).
  Failed requests are not stored, so retrying with the same key is safe. Derive keys from your own ids
  (`pay-<invoice>-<attempt>`), not random values, so a crashed worker reuses them.
- **Payment reports.** `/pay` also deduplicates on `payment_reference` per invoice.
- **Webhooks.** Delivery is at-least-once and unordered. Deduplicate on `event.id` (or `Billing-Event-Id`), and on
  `payment_request.dedupe_key` for charges. When order matters, fetch the current object (`GET /v1/invoices/{id}`)
  instead of trusting the event payload. Failed deliveries are retried with backoff for up to 3 days.

## 9. Test renewals with test clocks

Test clocks (test mode only) freeze time for the customers attached to them. Advancing a clock replays the billing
engine (renewals, payment requests, dunning) up to the new time, synchronously.

```bash
# 1. A clock frozen at "now"
curl https://<host>/v1/test_helpers/test_clocks -u sk_test_xxx: -d frozen_time=$(date +%s) -d name="renewal test"

# 2. A customer on that clock, and an active subscription. Pay its first invoice (latest_invoice): left open, it
#    goes through grace and dunning like any other invoice and can end the subscription before the renewal.
curl https://<host>/v1/customers -u sk_test_xxx: -d email=test@example.com -d test_clock=clock_...
curl https://<host>/v1/subscriptions -u sk_test_xxx: -d customer=cus_... \
  -d "items[0][price]=price_..." -d payment_behavior=allow_incomplete
curl https://<host>/v1/invoices/in_.../pay -u sk_test_xxx: -d payment_reference=test-charge-0

# 3. Jump past the period end: renewal invoice + invoice.payment_requested (phase grace)
curl https://<host>/v1/test_helpers/test_clocks/clock_.../advance -u sk_test_xxx: -d frozen_time=<period_end + 3600>

# 4. Jump past the grace window: subscription past_due, invoice.overdue
curl https://<host>/v1/test_helpers/test_clocks/clock_.../advance -u sk_test_xxx: -d frozen_time=<period_end + 90000>

# 5. Report the payment: subscription back to active
curl https://<host>/v1/invoices/in_.../pay -u sk_test_xxx: -d payment_reference=test-charge-1
```

Each `advance` call returns once the clock is `ready` again, so the next step can follow right away. Advance beyond
`dunning_max_days` to exercise the final action. Deleting the clock deletes its customers. Test-mode webhook
endpoints receive the events as usual; `GET /v1/events?type=invoice.*` shows what was emitted.

## 10. Optional: let customers pay through a payment gateway

Everything above uses merchant-reported payments, and it keeps working whether or not a gateway is connected. A
gateway only adds customer-present payments (hosted invoice page, Checkout, payment links, portal,
`POST /v1/payments`) and, where the gateway supports it, off-session renewals.

1. See which gateways this installation has: `GET /v1/payment_gateways/drivers` (credential fields, currencies,
   minimum amounts, capabilities). Included: `zarinpal`, `sep` (Saman), `mellat` (Behpardakht), `parsian` (PEC), `pasargad` (PEP), `stripe`, `paypal`; what each needs and what
   to register at the gateway is in [features/payment-gateways.md](features/payment-gateways.md).
2. Connect yours with your own merchant credentials, per mode (test-mode connections use the gateway's sandbox):

   ```bash
   curl https://billing.example.com/v1/payment_gateways -u "$KEY:" \
     -d driver=zarinpal -d name="Zarinpal" -d "credentials[merchant_id]=..." -d is_default=true
   ```

   or in the dashboard, Settings > Payment gateways. Credentials are write-only: responses show `••••1234`.
3. If the connection has a `webhook_url`, register it at the gateway. Gateways that send the customer back
   (`return_verify`) get a per-payment `/pay/return/{token}` URL automatically; allow your billing domain there if the
   gateway asks.
4. Start payments as before. `POST /v1/payments` picks `payment_gateway` (explicit), else the default or only
   active connection that collects the invoice currency and amount; with several and no default, pass
   `payment_gateway`. Hosted pages let the customer choose. Send the customer to `redirect_url`.
5. The result is always verified server-to-server (the return verification or the gateway's signed webhook) and
   reported to you as `payment.succeeded` / `payment.failed` and `invoice.paid`. The customer lands back on your
   `return_url` with `?payment=pay_...&payment_status=succeeded|failed|requires_action|...`.

Without any gateway, `POST /v1/payments`, checkout sessions with something due now and payment links without a trial
answer `400 payment_gateway_unavailable`; report payments with `/pay` as in section 5.

A gateway that is not supported yet is one driver class plus one config line: see
[features/payment-gateways.md](features/payment-gateways.md). The older env-configured `external` provider
(`BILLING_EXTERNAL_PAYMENT_*`, callbacks to `POST /webhooks/payments/external` signed with `X-Timestamp` /
`X-Signature: hex(hmac_sha256("<X-Timestamp>.<raw body>", secret))`) still works the same way, as a platform-wide
fallback used only when the account has no connection of its own that can collect.
