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
Store it; it cannot be retrieved later.

- Live mode requires `https`, a public domain name (no IP addresses, no `localhost`/`.internal`/`.local`) and port
  443, 8443 or 1024-65535. Test mode also accepts `http`.
- Changing `url` generates a new secret (returned once in that response).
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
- Order is not guaranteed and `created` has one-second resolution. Fetch the object from the API when order matters.
- Reply `2xx` to event types you do not handle.
- Keep your server clock in sync (NTP); skew beyond 5 minutes fails verification.
- Optionally allowlist the egress IPs shown in the dashboard (`billing.webhooks.egress_ips`) in addition to verifying signatures.

## Charging customers: `invoice.payment_requested`

For `collection_method=charge_automatically` this event is the "please charge now" signal. It is sent when a renewal invoice
is finalized and again every `payment_request_interval_hours` while the invoice is open (new `evt_` each time,
`attempt` and `next_request_at` in `data.payment_request`). Deduplicate on `(invoice.id, attempt)`. Report the outcome
with `POST /v1/invoices/{id}/pay` or `/payment_failed`; if nothing is reported the subscription goes `past_due` after the
grace window and requests continue on the dunning schedule.

## Retries and automatic disabling

- A delivery succeeds on any `2xx`. Anything else (3xx, 4xx, 5xx, timeout, TLS/connect error) is retried with exponential
  backoff (1 min, 5 min, 15 min, 30 min, 1 h, 2 h, 4 h, 8 h, then every 12 h, +/-10% jitter) for up to **3 days** in live mode.
  Test mode makes 3 attempts within a few hours.
- An endpoint that fails continuously for 3 days is **disabled** (`disabled_reason=failing`) and a
  `webhook_endpoint.disabled` event is sent to your other endpoints. Re-enable with `disabled=false`, then resend missed
  events (`GET /v1/events?delivery_success=false`). Events missed while disabled are not replayed automatically.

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
  deletes events and deliveries older than 30 days.
- Local development only: set `BILLING_WEBHOOK_ALLOW_PRIVATE=true` to let **test-mode** endpoints point at `http://localhost`.
