# Webhooks

The platform never moves money. It tells your systems what happened (and when to charge) with signed HTTPS
callbacks, and you report payment results back through the API (`POST /v1/invoices/{id}/pay`, `/payment_failed`).

## Register an endpoint

```
POST /v1/webhook_endpoints
url=https://example.com/billing/webhooks
enabled_events[]=invoice.*            # exact types, "invoice.*" families or "*"
```

The response contains `secret` (`whsec_...`). **It is shown only on create, `rotate_secret` and when the URL changes.**
Store it; the API never returns it again (dashboard users with developer access can reveal it, and every reveal is
written to the audit log).

- Live mode requires `https`, a public domain name (no IP addresses, no `localhost`/`.internal`/`.local`) and port
  443, 8443 or 1024-65535. Test mode also accepts `http`.
- Changing `url` generates a new secret (returned once in that response).
- `api_version` may be passed on create; only the current version (`config('billing.api_version')`) is accepted. The
  endpoint returns it (`null` when not given) and it cannot be changed. Events are rendered in that single version.
- `POST /v1/webhook_endpoints/{id}` with `disabled=true|false` pauses or resumes delivery. Disabled endpoints receive nothing.
- At most 16 endpoints per account and mode. Test and live mode are separate; a test event can never reach a live endpoint.
- `POST /v1/webhook_endpoints/{id}/test` sends a `test.webhook` event to that endpoint only.
- `GET /v1/webhook_endpoints/{id}/deliveries?expand[]=data.attempts` lists delivery attempts (status codes, errors, resolved IP).
- `POST /v1/webhook_deliveries/{id}/resend` and `POST /v1/events/{id}/resend` (`webhook_endpoint=we_...`) resend an event
  (up to 30 days old). They do not cancel automatic retries, so stay idempotent.

## The request

`POST` with `Content-Type: application/json`, a body shaped like `GET /v1/events/{id}`
(`id`, `type`, `created`, `livemode`, `data.object`, `data.previous_attributes`, `request`) and these headers:

| Header | Meaning |
|---|---|
| `Billing-Signature` | `t=<unix>,v1=<hex>[,v1=<hex>]` |
| `Billing-Event-Id` | `evt_...`, your deduplication key |
| `Billing-Delivery-Attempt` | 1, 2, 3, ... |

The signature is `HMAC_SHA256(key = whsec_..., message = "<t>.<raw body>")`, hex encoded. A new `t` and signature are
generated for every attempt; the body is identical across retries. During a secret rotation the header carries one
`v1` per active secret: accept the request if **any** `v1` matches.

Always verify against the **raw request body** (not re-encoded JSON), compare in constant time and reject
timestamps older than 5 minutes.

### PHP

```php
function verifyBillingSignature(string $rawBody, string $header, string $secret, int $tolerance = 300): bool
{
    $timestamp = null;
    $signatures = [];

    foreach (explode(',', $header) as $part) {
        [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($key === 't') {
            $timestamp = ctype_digit($value) ? (int) $value : null;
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

// Laravel: verifyBillingSignature($request->getContent(), $request->header('Billing-Signature', ''), config('services.billing.webhook_secret'))
```

### Node.js (Express)

```js
const crypto = require('crypto');
const express = require('express');

function verifyBillingSignature(rawBody, header, secret, tolerance = 300) {
  const parts = header.split(',').map((p) => p.trim().split('='));
  const t = Number((parts.find(([k]) => k === 't') || [])[1]);
  const signatures = parts.filter(([k]) => k === 'v1').map(([, v]) => v);

  if (!Number.isInteger(t) || signatures.length === 0) return false;
  if (Math.abs(Date.now() / 1000 - t) > tolerance) return false;

  const expected = crypto.createHmac('sha256', secret).update(`${t}.`).update(rawBody).digest('hex');

  return signatures.some(
    (s) => s.length === expected.length && crypto.timingSafeEqual(Buffer.from(s), Buffer.from(expected)),
  );
}

const app = express();
app.post('/billing/webhooks', express.raw({ type: 'application/json' }), (req, res) => {
  if (!verifyBillingSignature(req.body, req.get('Billing-Signature') || '', process.env.BILLING_WEBHOOK_SECRET)) {
    return res.sendStatus(400);
  }
  const event = JSON.parse(req.body.toString('utf8'));
  // store event.id first; ignore it if already processed
  res.sendStatus(200);
});
```

## Receiving events correctly

- Return a `2xx` quickly (10 second limit), do the real work afterwards. Redirects (3xx) count as failures: register the final URL.
- Delivery is at-least-once. Deduplicate on `event.id`.
- Order is not guaranteed and `created` has one-second resolution. Every event carries `object_version` (not in
  Stripe): a counter per `data.object.id`, raised in the transaction that made the change, so it follows commit order.
  Store the highest version you applied per object and ignore an event with a lower one; no refetch needed.
- Reply `2xx` to event types you do not handle.
- Keep your server clock in sync (NTP); skew beyond 5 minutes fails verification.
- Optionally allowlist the egress IPs shown in the dashboard (`billing.webhooks.egress_ips`) in addition to verifying signatures.

## Event types

`data.object` is the resource the event is about, serialized exactly as the API returns it (so `customer.*` carries a
customer, `invoice.*` an invoice). `data.previous_attributes` holds the old values of changed fields on `*.updated` events.
Events extend the object with extra keys only where noted. Subscribe with an exact type, a family wildcard or `*`:

- `*` matches every type below. `test.webhook` is the one exception: it is sent only to the endpoint you call `/test` on
  and is never matched by any selector.
- `family.*` matches every type starting with `family.`, so `invoice.*` does not include `invoiceitem.*` or `invoice_payment.*`, while `customer.*`
  includes `customer.subscription.*`, `customer.discount.*` and `customer.tax_id.*`. Narrower selectors such as
  `customer.subscription.*` and `billing.meter.*` work too. A selector that matches no type is rejected.

### Customers

| Type | Fires when | `data.object` |
|---|---|---|
| `customer.created` / `updated` / `deleted` | A customer is created, changed or deleted. | customer |
| `customer.discount.created` / `updated` / `deleted` | A discount is attached to, changed on or removed from a customer. | discount |
| `customer.tax_id.created` / `deleted` | A tax ID is added to or removed from a customer. | tax_id |

### Catalog

| Type | Fires when | `data.object` |
|---|---|---|
| `product.created` / `updated` / `deleted` | A product is created, changed (including archiving) or deleted. | product |
| `price.created` / `updated` | A price is created or changed (including archiving). | price |
| `price.deleted` | Selectable for parity, never sent: prices cannot be deleted here, archive them instead (`price.updated`). | price |
| `coupon.created` / `updated` / `deleted` | A coupon is created, changed or deleted. | coupon |
| `promotion_code.created` / `updated` | A promotion code is created or changed (for example deactivated). | promotion_code |
| `tax_rate.created` / `updated` | A tax rate is created or changed. | tax_rate |

### Subscriptions

| Type | Fires when | `data.object` |
|---|---|---|
| `customer.subscription.created` | A subscription is created, including `incomplete` ones awaiting their first payment. | subscription |
| `customer.subscription.updated` | Any change: status (`active`, `past_due`, `unpaid`, ...), items, period roll on renewal, cancellation scheduled. Check `previous_attributes`. | subscription |
| `customer.subscription.deleted` | The subscription ended: canceled now, canceled at period end, or canceled by dunning. An `incomplete` subscription that expires sends `customer.subscription.updated` (status `incomplete_expired`) instead. | subscription |
| `customer.subscription.paused` / `resumed` | The subscription was paused (status `paused`: full freeze, no events for it until resumed) or resumed (a new period starts; the resume invoice follows with the usual `invoice.*` events). Not emitted for `pause_collection`, which sends `customer.subscription.updated`. | subscription |
| `customer.subscription.trial_will_end` | Once, three days before `trial_end` (immediately if the trial is shorter). Use it to ask for a payment method. | subscription |
| `subscription_schedule.created` / `updated` | A schedule is created or changed. | subscription_schedule |
| `subscription_schedule.released` / `canceled` / `completed` | A schedule was released (subscription continues on its own), canceled, or ran through its last phase. | subscription_schedule |
| `subscription_schedule.aborted` | The managed subscription was canceled by dunning (`payment_failed`), which ends the schedule. | subscription_schedule |
| `subscription_schedule.expiring` | Seven days before the last phase of a `not_started` or `active` schedule ends (immediately when it ends sooner). Once per end date: changing the phases so the schedule ends later sends it again before the new end. Not sent while the subscription is `paused`. | subscription_schedule |

### Invoices

| Type | Fires when | `data.object` |
|---|---|---|
| `invoice.created` | A draft invoice is created (including renewal invoices). | invoice |
| `invoice.updated` | An invoice changes. | invoice |
| `invoice.finalized` | The invoice becomes `open`, is numbered and immutable. | invoice |
| `invoice.finalization_failed` | Automatic finalization of a draft failed because the customer has no valid tax location for automatic tax. Sent once; finalization is retried every hour for 72 hours and the reason is in `last_finalization_error`. | invoice |
| `invoice.paid` | The invoice reached `paid` (a payment report, a provider callback or a zero amount). | invoice |
| `invoice.payment_succeeded` | A payment against the invoice succeeded. | invoice |
| `invoice.payment_failed` | A payment attempt failed (reported via `/payment_failed` or by the provider). | invoice |
| `invoice.payment_action_required` | A payment for the invoice needs the customer at the gateway (sent with `payment.requires_action` when the payment belongs to an invoice). | invoice |
| `invoice.payment_requested` | Please charge this invoice now: see below. | invoice + `payment_request`, `hosted_invoice_url` |
| `invoice.overdue` | The grace window ended unpaid and the subscription moved to `past_due`. Dunning starts. | invoice |
| `invoice.voided` / `marked_uncollectible` | The invoice was voided, or written off (manually or by the dunning final action). Done manually on the overdue invoice, the subscription returns to `active` when nothing else is overdue. | invoice |
| `invoice.sent` | A `send_invoice` invoice was sent to the customer. | invoice |
| `invoice.upcoming` | Once per period, `billing.collection.upcoming_invoice_days` (default 7) before renewal of a `charge_automatically` subscription. The object is a preview: its `id` (`upcoming_in_...`) is new on every preview, so do not store or deduplicate on it. | invoice preview |
| `invoice.will_be_due` | Once per invoice, `billing.collection.will_be_due_days` (default 3, 0 turns it off) before the `due_date` of an open `send_invoice` invoice that still has an amount remaining (on the next engine run when the invoice is due sooner). Not sent while collection is paused. Use it for payment reminders. | invoice |
| `invoice.deleted` | A draft invoice was deleted. | invoice |
| `invoice.overpaid` | The invoice became `paid` by a payment larger than `amount_remaining`. The excess is credited to the customer balance (`customer.updated`) and shown in `amount_overpaid`. Sent right after `invoice.paid`. | invoice |
| `invoice_payment.paid` | A payment was recorded against an invoice (a `/pay` report, a provider payment or Checkout), partial ones included. `invoice` names the invoice; `payment.type` is `payment` or `out_of_band`. One per reported payment; a repeated report with the same `payment_reference` sends nothing. | invoice_payment |
| `invoiceitem.created` / `updated` / `deleted` | A pending invoice item changed. | invoiceitem |
| `credit_note.created` / `updated` / `voided` | A credit note was issued, changed or voided. `updated` also follows the reversal of a refund the note names: the entry's `status` becomes `reversed` and its amount moves to `credit_amount` (customer balance credit); `previous_attributes.credit_amount`, `previous_attributes.refunds`. | credit_note |

### Payments

Sent when a payment provider reports back (hosted invoice, Checkout); not sent for plain `/pay` and `/payment_failed` reports.

| Type | Fires when | `data.object` |
|---|---|---|
| `payment.succeeded` / `failed` | The provider reported success or failure (a `canceled` outcome, including `abandoned` by reconciliation, sends no event). | payment |
| `payment.requires_action` | The provider needs the customer to act. | payment |
| `payment.requires_refund` | Money was collected that billing does not keep: a payment succeeded for an invoice that no longer needs it (voided, already paid, unless the merchant reported that payment there under its `provider_reference`), or a gateway reported another amount than the payment and its driver did not refund it (sent after `payment.failed`, `failure_code` `amount_mismatch`, the reported values in `provider_details`), or the merchant reported the payment under its `provider_reference` for less than the gateway collected (`provider_details.over_collected_amount` is the difference). Refund it at your provider, then record it (`POST /v1/payments/{id}/refunds`, up to the reported amount in its currency) unless the gateway's webhook does; `requires_refund_at` is cleared once it is fully refunded (for an over-collection, once refunds reach `over_collected_amount`). Sent again when such a refund fails later. | payment |
| `payment.refunded` | A refund was recorded as succeeded (directly, or a pending one completed). `previous_attributes.refunded_amount`; `previous_attributes.requires_refund_at` when it cleared the "refund required" flag. | payment |
| `refund.created` | A refund was recorded or issued (any status; also refunds mirrored from Stripe or PayPal). | refund |
| `refund.updated` | A recorded refund changed status: a pending one completed, failed or was canceled, or a succeeded one was reversed (reported failed or canceled by the gateway's webhook for refunds Stripe or PayPal issued or reported, `issued_via` `gateway` or `mirrored`; by the merchant through `POST /v1/payments/{id}/refunds/{re}` or the dashboard for refunds the merchant recorded and for other gateways), which gives its amount back to `refunded_amount` and the refundable amount. `previous_attributes.status`. | refund |
| `refund.failed` | A refund ended `failed` (sent after `refund.updated`). If the payment's money was never kept (see `payment.requires_refund`), `payment.requires_refund` is sent again. | refund |

### Usage and checkout

| Type | Fires when | `data.object` |
|---|---|---|
| `billing.meter.created` / `updated` / `deactivated` / `reactivated` | A usage meter changed. | billing.meter |
| `checkout.session.completed` | A Checkout Session was completed. | checkout.session |
| `checkout.session.expired` | An open Checkout Session expired. | checkout.session |
| `checkout.session.async_payment_succeeded` / `async_payment_failed` | A delayed payment of a completed session settled or failed. | checkout.session |
| `billing_portal.configuration.created` / `updated` | A customer portal configuration changed. | billing_portal.configuration |
| `billing_portal.session.created` | A portal session was created. | billing_portal.session |

### Entitlements

| Type | Fires when | `data.object` |
|---|---|---|
| `entitlements.active_entitlement_summary.updated` | The set of features a customer has changed (subscription status or items, product features, feature archived). `previous_attributes.entitlements` holds the old set. See `docs/features/entitlements.md`. | entitlements.active_entitlement_summary |

### Payment methods, quotes, payment links, credits, tax and reports

Details in the matching guide under `docs/features/`.

| Type | Fires when | `data.object` |
|---|---|---|
| `payment_method.attached` / `detached` / `updated` | A saved payment method was attached to a customer, detached or changed. | payment_method |
| `quote.created` / `finalized` / `accepted` / `canceled` | A quote was created, finalized (sent), accepted (its subscription or invoice exists) or canceled (also when it expires). | quote |
| `quote.will_expire` | An open quote expires in three days. | quote |
| `payment_link.created` / `updated` | A payment link was created or changed. | payment_link |
| `billing.credit_grant.created` / `updated` | A credit grant was created, changed, expired or voided. | billing.credit_grant |
| `billing.credit_balance_transaction.created` | Credit was granted, applied to an invoice, given back or expired. | billing.credit_balance_transaction |
| `customer.subscription.pending_update_applied` / `pending_update_expired` | A `pending_if_incomplete` update was paid and applied, or lapsed unpaid. | subscription |
| `tax.settings.updated` | The account's tax settings changed. | tax.settings |
| `account.updated` | The platform approved or revoked live access, suspended or unsuspended the account, or the owner changed the name, support email, country, default currency, language, time zone or digit/rial display in the dashboard. `previous_attributes` holds the old values of the changed top-level fields. Sent to test endpoints always, and to live endpoints when the account has (or just lost) live access. | account |
| `reporting.report_run.succeeded` / `failed` | A report run finished. The event carries the plain file URL, which needs a key with `report_runs` access. | reporting.report_run |

### Test clocks (test mode only)

| Type | Fires when | `data.object` |
|---|---|---|
| `test_helpers.test_clock.created` / `advancing` / `ready` / `advanced` / `deleted` | A test clock was created, started advancing, is ready again, finished advancing or was deleted. `advanced` is the final step of an advance; use `ready` to resume work. | test_clock |
| `test_helpers.test_clock.internal_failure` | An advance failed: the clock's `status` is `internal_failure` and its `frozen_time` did not move. | test_clock |

### Webhook endpoints

| Type | Fires when | `data.object` |
|---|---|---|
| `webhook_endpoint.disabled` | An endpoint kept failing until a delivery's retries ran out (about 3 days) and was disabled (`disabled_reason=failing`). Delivered to your other enabled endpoints that listen to it, never to the disabled one; the account's owners, admins and developers are also emailed. | webhook_endpoint |
| `test.webhook` | You called `POST /v1/webhook_endpoints/{id}/test`. Only that endpoint receives it. | `{id, object: "test", message}` |

## Charging customers: `invoice.payment_requested`

For `collection_method=charge_automatically` this event is the "please charge now" signal. It is the counterpart of Stripe's
`invoice.payment_attempt_required`, which is not sent separately. It is sent when a renewal invoice
is finalized and again every `payment_request_interval_hours` during the grace window (new `evt_` each time). Report the
outcome with `POST /v1/invoices/{id}/pay` or `/payment_failed`; if nothing is reported the subscription goes `past_due`
after the grace window and requests continue on the dunning schedule. Reporting a payment stops the requests.

`data.object` is the invoice plus a `payment_request` object and `hosted_invoice_url`:

| `payment_request` field | Meaning |
|---|---|
| `attempt` | 1, 2, 3, ... per invoice. Deduplicate on `(invoice.id, attempt)`, or use `dedupe_key`. |
| `phase` | `grace` (subscription still `active`), `dunning` (after `past_due`) or `incomplete` (first invoice of an `incomplete` subscription). |
| `requested_at` / `next_request_at` | Unix times of this request and of the next scheduled one (`null` when none follows). |
| `deadline_at` | End of the current phase: grace end, or dunning end after `dunning_max_days`. |
| `access_cutoff_at` | When the subscription loses (or lost) access while requests continue, or `null` when no cutoff applies. |
| `dunning_policy` | Id of the dunning policy this schedule comes from, or `null` for the account settings. |
| `retryable` | `false` after a hard decline (for example a stolen or closed card), so you can stop retrying the same instrument. |
| `last_payment_error` | `{code, message}` of the last reported failure, or `null`. |
| `amount_due`, `amount_remaining`, `currency` | Amounts in minor units. |
| `dedupe_key` | `"<invoice id>:<attempt>"`. |

```json
{
  "id": "evt_01hx...",
  "type": "invoice.payment_requested",
  "created": 1767312000,
  "livemode": false,
  "data": {
    "object": {
      "id": "in_01hx...",
      "object": "invoice",
      "customer": "cus_01hx...",
      "subscription": "sub_01hx...",
      "status": "open",
      "collection_method": "charge_automatically",
      "amount_due": 2900,
      "currency": "usd",
      "hosted_invoice_url": null,
      "payment_request": {
        "attempt": 2,
        "phase": "grace",
        "requested_at": 1767312000,
        "next_request_at": 1767333600,
        "deadline_at": 1767398400,
        "retryable": true,
        "last_payment_error": null,
        "amount_due": 2900,
        "amount_remaining": 2900,
        "currency": "usd",
        "dedupe_key": "in_01hx...:2"
      }
    }
  },
  "request": {"id": null, "idempotency_key": null}
}
```

## Retries and automatic disabling

- A delivery succeeds on any `2xx`; only the status line counts, and a response body over 1 MiB is cut off, not treated as a failure. Anything else (3xx, 4xx, 5xx, timeout, TLS/connect error) is retried with exponential
  backoff (1 min, 5 min, 15 min, 30 min, 1 h, 2 h, 4 h, 8 h, then every 12 h, +/-10% jitter) for up to **3 days** in live mode.
  Test mode makes 3 attempts within a few hours.
- An endpoint that keeps failing until a delivery's last retry (60 to 72 hours after the first failure) is **disabled** (`disabled_reason=failing`) and a
  `webhook_endpoint.disabled` event is sent to your other endpoints. Re-enable with `disabled=false`, then resend missed
  events with `POST /v1/events/{id}/resend`. `GET /v1/events?delivery_success=false` only lists deliveries that were
  abandoned when the endpoint was disabled: events emitted while it was disabled were never scheduled for it, so find
  them with `GET /v1/events?created[gte]=<disabled_at>`. They are not replayed automatically.
- The account's owners, admins and developers are told by email and in the dashboard's notification panel: once when
  an endpoint has been failing for `billing.webhooks.failing_notice_after_hours` (default 24; 0 turns the warning off),
  and again when it is disabled. A success or re-enabling the endpoint ends the streak, so a new streak warns again.

## Secret rotation

`POST /v1/webhook_endpoints/{id}/rotate_secret` with `expire_current_secret_in_hours` (0-24, default 24).
The new `secret` is returned once. Until the old secret expires, every request carries two `v1` signatures, so you can
deploy the new secret without downtime. Rotating again replaces the pending old secret (only two are ever active).

## How we keep webhooks from being hijacked or misrouted

- **Tenant and mode isolation.** Events and endpoints are account + mode scoped. Right before sending, the delivery job
  re-asserts `event.account_id == endpoint.account_id` and equal `livemode`; otherwise nothing is sent and the delivery is
  marked failed with `tenant_mismatch`.
- **SSRF guard.** At every delivery the host is resolved once, every A/AAAA answer must be public (private, loopback,
  link-local, CGNAT, multicast and reserved IPv4/IPv6 ranges are refused, including IPv4-mapped/6to4/NAT64 forms), and the
  request is pinned to the validated IP (`CURLOPT_RESOLVE`) so DNS rebinding cannot swap the target. Redirects are never
  followed, TLS 1.2+ is required, proxies are ignored, 10 second timeout, response size capped, 2 KB of response stored.
- **Endpoint ownership.** Writes need a secret key or a restricted key with `webhook_endpoints: write`. Secrets are
  encrypted at rest and never appear in events, logs or later API responses. Changing the URL regenerates the secret.
- **Defense in depth.** Run the `webhooks` queue workers (`php artisan queue:work --queue=webhooks,default`) behind an egress
  firewall that blocks RFC1918, link-local and cloud metadata ranges.

## Operations

- Scheduler: `billing:webhooks:dispatch-due` (every minute) queues retries that are due; `billing:webhooks:prune` (daily)
  deletes events and deliveries older than 30 days, except the events report history is replayed from
  (`customer.subscription.created/updated/deleted/paused/resumed`, `invoice.payment_failed`), which are kept for
  `BILLING_REPORT_EVENT_RETENTION_DAYS` (400) without their deliveries. They stay listed in `GET /v1/events`.
- Local development only: set `BILLING_WEBHOOK_ALLOW_PRIVATE=true` to let **test-mode** endpoints point at `http://localhost`.
