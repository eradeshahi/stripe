# Spec: Events and Webhooks (M11)

Sources: docs.stripe.com/webhooks, /webhooks/signatures (read live, 2026-10), API reference pages for Event, WebhookEndpoint (create/list/retrieve/update/delete) and Events list, OWASP SSRF Prevention Cheat Sheet. Parts marked "(knowledge)" come from prior knowledge, not from a page fetched during this run (the Stripe docs are not public about exact retry intervals).

---

## 1. Objects

### 1.1 Event (Stripe)

| Field | Type | Keep | Notes |
|---|---|---|---|
| `id` | string `evt_…` | yes | Unique; receivers dedupe on it. |
| `object` | `"event"` | yes | |
| `api_version` | string, nullable | yes | Version used to render `data` at creation. Never changes afterwards. We have a single version: emit a constant (`config('billing.api_version')`, e.g. `2026-10-30`). |
| `account` | string, nullable | no | Connect only. We use account tenancy instead (no Connect). |
| `context` | string, nullable | no | |
| `created` | unix seconds | yes | Second resolution: several events can share it. Never use it for ordering. |
| `data.object` | object | yes | Snapshot of the resource at event time (same JSON as the API would return, no expansions). |
| `data.previous_attributes` | object | yes | Only on `*.updated`: the changed top-level fields with their OLD values (nested objects are reported whole for the changed key; for `metadata` only changed keys, a removed/new key has old value `null`). |
| `livemode` | bool | yes | |
| `pending_webhooks` | int | yes | Number of endpoint deliveries not yet successful (not yet 2xx). Decremented on success or when delivery is abandoned. |
| `request` | `{id, idempotency_key}` nullable | yes | `request.id` = `req_…` of the API call that caused it; both null when caused by the engine/scheduler/dashboard. |
| `type` | string | yes | Dotted lowercase, e.g. `invoice.paid`. |

Stripe retention: events are listable for 30 days. We mirror that (prune job, default 30 days; deliveries pruned with them).

### 1.2 WebhookEndpoint (Stripe)

| Field | Type | Keep | Notes |
|---|---|---|---|
| `id` | `we_…` | yes | |
| `object` | `"webhook_endpoint"` | yes | |
| `api_version` | string, nullable | yes | Accepted on create (only the current version), returned, not updatable. See 10.1. |
| `application` | string, nullable | no | Connect. |
| `created` | unix | yes | |
| `description` | string, nullable | yes | |
| `enabled_events` | string[] | yes | `["*"]` = all events except "explicit selection only" ones (none for us in v1). |
| `livemode` | bool | yes | |
| `metadata` | map | yes | Usual 50/40/500 limits. |
| `secret` | string `whsec_…`, nullable | yes | Returned ONLY on create (and on rotate). Stripe's dashboard can reveal it again; the API cannot. We store it encrypted (Laravel `encrypted` cast) because we need it to sign; never exposed afterwards. |
| `status` | `enabled` \| `disabled` | yes | |
| `url` | string | yes | |

Our additions (non-Stripe, kept out of the public JSON unless noted): `disabled_reason` (`manual` \| `failing` ; exposed), `disabled_at`, `last_success_at`, `first_failure_at` (start of the current failing streak, nullable), `previous_secret` (encrypted) + `previous_secret_expires_at`, `url_host_hash`.

Limits: Stripe allows at most 16 endpoints per account/mode. We enforce 16 per account+livemode (422/400 `resource_limit`... use error `type=invalid_request_error`, `code=webhook_endpoint_limit`).

### 1.3 Delivery attempt (our own; Stripe shows it only in the dashboard)

`webhook_deliveries` (one row per event x endpoint) and `webhook_delivery_attempts` (one row per HTTP try).

Delivery: `id` (`whd_…`), `account_id`, `livemode`, `event_id`, `webhook_endpoint_id`, `status` (`pending` \| `succeeded` \| `failed`), `attempt_count`, `next_attempt_at`, `last_attempt_at`, `succeeded_at`, `abandoned_at`, `trigger` (`auto` \| `manual`).
Attempt: `id`, `delivery_id`, `attempt_number`, `started_at`, `duration_ms`, `request_url`, `resolved_ip`, `http_status` (nullable), `error` (`connect`, `timeout`, `tls`, `blocked_destination`, `redirect`, `http_4xx`, `http_5xx`, `tenant_mismatch`, `endpoint_disabled`), `response_body` (truncated to 2 KB), `response_headers` (allowlist, optional), `signature_t`.

---

## 2. API

All under `/v1`, standard conventions from PLAN 2.2. Scope for restricted keys: `webhook_endpoints` (read/write), `events` (read).

### 2.1 Events
- `GET /v1/events/{id}` retrieve (404 once pruned).
- `GET /v1/events` list, newest first. Params: `created` (int or `{gt,gte,lt,lte}`), `delivery_success` (bool; `false` = events still pending or having at least one abandoned/failed delivery), `type` (exact name or wildcard with `*`, e.g. `invoice.*`), `types[]` (up to 20 exact names; `type` and `types` together is an error), `limit` 1-100 default 10, `starting_after`, `ending_before`. Only last 30 days.
- Events are immutable. No create/update/delete (Stripe has none).
- Our extension: `POST /v1/events/{id}/resend` body `{webhook_endpoint}` (required). Creates a manual delivery for that endpoint; allowed up to 30 days after creation; does not stop automatic retries of an existing pending delivery (Stripe states the same for manual resend). Rejected if endpoint disabled.
- Our extension: `POST /v1/webhook_endpoints/{id}/test` -> emits a synthetic `ping`-style event? Stripe has no such API (the CLI `stripe trigger` creates real objects). We send a `test.webhook` event (`data.object = {id: "test_...", object: "test", message}`) only to that endpoint, flagged `livemode` per endpoint. It is not listed in `enabled_events` filtering (always delivered to the named endpoint).

### 2.2 WebhookEndpoint
- `POST /v1/webhook_endpoints`: `url` (required), `enabled_events[]` (required, non-empty; each in catalog or `*`; unknown name -> 400 `invalid_request_error`, `param=enabled_events[i]`), `description`, `metadata`. Returns object WITH `secret`. Validation of `url` per section 6 (scheme, host, port, no credentials, length <= 2048). Duplicate URLs are allowed in Stripe; we allow them too.
- `GET /v1/webhook_endpoints/{id}`: never returns `secret` (null).
- `GET /v1/webhook_endpoints`: list (limit/starting_after/ending_before).
- `POST /v1/webhook_endpoints/{id}` update: `url`, `enabled_events[]`, `description`, `metadata`, `disabled` (bool). Not updatable: `api_version`, `connect`. Our rule: changing `url` to a different host or any different value regenerates the secret and returns it once in this response (PLAN 2.6.5). `disabled=true` -> status `disabled` (reason `manual`); `disabled=false` -> `enabled`, clears `first_failure_at`/failing reason. Re-enabling re-runs URL validation.
- `DELETE /v1/webhook_endpoints/{id}` -> `{id, object, deleted:true}`. Pending deliveries for it are abandoned (no further retries).
- Our extension: `POST /v1/webhook_endpoints/{id}/rotate_secret` body `{expire_current_secret_in_hours}` (0-24, default 24). Section 4.4.
- Our extension: `GET /v1/webhook_endpoints/{id}/deliveries` list with attempts (expandable `attempts`), filters `status`, `event`.

### 2.3 Events emitted by webhook-related actions
`webhook_endpoint.created|updated|deleted` are NOT Stripe events; we emit only `webhook_endpoint.disabled` (PLAN) and add `webhook_endpoint.created/updated/deleted` to the audit log, not the events stream (avoids leaking secret-bearing snapshots; snapshots never include `secret`). `webhook_endpoint.disabled` is delivered to the account's OTHER enabled endpoints subscribed to it, plus dashboard banner/notification.

---

## 3. Event creation and fan-out

1. A domain service finishes a state change inside a DB transaction and calls `EventRecorder::record($type, $resource, $previousAttributes = null)`.
2. The recorder writes the `events` row (id, account_id, livemode, type, `data` JSON snapshot, previous_attributes JSON, request_id, idempotency_key, api_version) in the SAME transaction as the change (no event for rolled-back change).
3. After commit (`DB::afterCommit`) it dispatches `FanOutEvent(event_id)`:
   - select endpoints `where account_id = event.account_id and livemode = event.livemode and status = enabled` and (`enabled_events` contains `*` or the exact type; also support suffix wildcard `invoice.*` as a convenience);
   - create one `webhook_deliveries` row per endpoint (unique `(event_id, webhook_endpoint_id, trigger='auto')`), set `events.pending_webhooks = count`, dispatch `DeliverWebhook(delivery_id)`.
4. Snapshot content: render the resource via its API Resource class (same shape as the API), without expansions, at record time. Never include secrets (`client_secret`, `whsec`, API key material).
5. Event order is not guaranteed on the wire (Stripe says the same). We try to preserve creation order per endpoint on first attempt (queue FIFO), but receivers must not rely on it. Recommend in docs: fetch the object from the API when ordering matters; do not use `created` to order; dedupe by `event.id`.
6. Events created from test clock advancing carry the frozen-clock time in `created`.
7. Resource-level `*.updated` events: only emit when at least one attribute actually changed (compare before/after; `previous_attributes` is then non-empty).

---

## 4. Signing

### 4.1 Stripe's scheme
Header `Stripe-Signature: t=1492774577,v1=5257a869e7ec...,v0=6ffbb59b...`
- `t` = unix timestamp when the signature was generated (regenerated on every delivery attempt, including retries).
- `v1` = hex HMAC-SHA256 of `"{t}.{raw_body}"` with the endpoint secret (`whsec_…`) as key (use the whole string, Stripe's libs use the secret as-is).
- Several `v1=` entries can be present (during secret rolling: one per active secret). `v0` is a dummy signature in test mode for testing only.
- Verification: parse header, recompute with the raw bytes of the body (not re-serialized JSON), constant-time compare against any `v1`, reject if `|now - t| > tolerance`. Library default tolerance 300 s; tolerance 0 disables the check (never do that).
- Request: `POST`, `Content-Type: application/json; charset=utf-8`, `User-Agent: Stripe/1.0 (+https://stripe.com/docs/webhooks)`.

### 4.2 Our header (PLAN 2.6.1)
`Billing-Signature: t=<unix>,v1=<hex>[,v1=<hex>]`
- Exactly `hash_hmac('sha256', $t.'.'.$rawBody, $secret)`; no `v0`.
- Key = the full `whsec_…` string.
- Compute per attempt with a fresh `t`; body bytes are the stored `events` JSON payload serialized once at delivery (the same bytes signed and sent).
- Additional headers: `Billing-Event-Id: evt_…`, `Billing-Delivery-Attempt: <n>`, `Content-Type: application/json`, `User-Agent: Billing-Webhooks/1.0`, `Accept: */*`. No cookies, no `Authorization`.
- Event id inside body is the dedupe key; deliveries of the same event to the same endpoint carry the identical body across retries.

### 4.3 Secret format
`whsec_` + 32 random bytes base64url (or 40+ alnum chars). Generated with `random_bytes`. Stored encrypted; the secret is revealed only in create/rotate/URL-change responses (and optionally a one-time dashboard reveal modal; no "click to reveal later" - we keep it stricter than Stripe).

### 4.4 Rotation / expiring secrets
- `rotate_secret`: new `secret` becomes current; old becomes `previous_secret` with `previous_secret_expires_at = now + N hours` (N in 0..24, default 24; 0 = expire immediately).
- While `previous_secret_expires_at > now` every delivery signs with both: `t=...,v1=<new>,v1=<old>`.
- A second rotation while one is pending: the pending previous secret is replaced (only 2 secrets are ever active).
- A scheduled cleanup (or lazy check at signing time) nulls the expired previous secret.
- Response of rotate returns the endpoint with the new `secret` once.
- Audit log + dashboard show "rotation pending until ...".

### 4.5 Receiver best practices (goes into docs/webhooks.md)
Return 2xx quickly before heavy work; verify with raw body; dedupe by event id (store processed ids); do not depend on order; handle duplicates; use HTTPS; roll secrets periodically; keep the endpoint reachable (redirects count as failures); reply to unknown event types with 2xx; respond within 10 s.

---

## 5. Delivery, retries, auto-disable

### 5.1 Success criteria
2xx = success. Everything else is failure: 3xx (redirects are NOT followed; Stripe also treats 3xx as failed), 4xx, 5xx, connect error, TLS error (TLS >= 1.2 required), timeout. Stripe's dashboard shows e.g. "(Unable to connect)", "(302) ERR", "(Timed out)".

### 5.2 State machine (delivery)
```
pending --(2xx)--------------------------------> succeeded   (events.pending_webhooks--)
pending --(failure, retries remaining)---------> pending     (next_attempt_at = backoff)
pending --(failure, window exhausted)----------> failed      (abandoned_at set, pending_webhooks--)
pending --(endpoint disabled/deleted)----------> failed      (error=endpoint_disabled)
failed  --(manual resend)----------------------> new delivery row with trigger=manual
```
`succeeded` and `failed` are terminal. A delivery job re-checks `status=pending` at start (idempotent against duplicate queue runs); lock the row (`lockForUpdate`) between "decide to send" and "record attempt".

### 5.3 Schedule
- Live mode: exponential backoff for up to 3 days (72 h) from the first attempt. Stripe does not publish exact intervals. (knowledge/our choice) Attempt offsets from first attempt: 0, 1 min, 5 min, 15 min, 30 min, 1 h, 2 h, 4 h, 8 h, 12 h, then every 12 h until 72 h => 17 attempts max. Add +/-10% jitter on every delay except the first.
- Test mode (`livemode=false`): 3 attempts within a few hours: 0, +30 min, +2 h (Stripe: "three times within a few hours").
- Constants in `config/billing.php` (`webhooks.live_backoff_seconds`, `webhooks.test_backoff_seconds`, `webhooks.retry_window_hours = 72`).
- Retry decision is re-evaluated each time: if the endpoint is disabled/deleted by then, no more attempts (Stripe: no retries if the destination was disabled or deleted; disable-then-re-enable before the next scheduled attempt keeps the retries).
- HTTP 410 Gone or 404 do not special-case; keep retrying (Stripe does).
- 429/503 with `Retry-After`: optionally honor, capped to 1 h (nice to have).

### 5.4 Timeouts and limits
Connect timeout 5 s, total timeout 10 s (PLAN). Request body size: event JSON, cap 256 KB (events are small). Store only the first 2 KB of response body. No keep-alive reuse across tenants (one request = one connection, see SSRF).

### 5.5 Auto-disable
Stripe: continuously failing endpoints are eventually disabled (they email the account) after days of failures. Our rule (PLAN: 3 days):
- `first_failure_at` is set on the first failed attempt when it is null; cleared on any success.
- After each failed attempt, if `now - first_failure_at >= 72 h` and there was no success since => set `status=disabled`, `disabled_reason=failing`, `disabled_at=now`; abandon all pending deliveries of the endpoint; emit `webhook_endpoint.disabled` (snapshot of the endpoint without secret) to the account's other endpoints; create dashboard notification; optionally email account owners (M15).
- Also if an endpoint has had zero successes and the very first event is abandoned, treat the same.
- Re-enable manually (`disabled=false` or dashboard). After re-enable, events that happened while disabled are NOT replayed automatically; user can resend from the events list (filter `delivery_success=false`).

### 5.6 Queue
`DeliverWebhook` is a queued job on its own queue (`webhooks`), `tries=1` (we manage retries ourselves via `next_attempt_at`), and a scheduler command `billing:webhooks:dispatch-due` (every minute) picks `pending` deliveries with `next_attempt_at <= now` (chunked, `skipLocked`). This keeps retries durable across restarts and keeps worker count independent from queue delays. Different endpoints deliver concurrently; no head-of-line blocking per account.

---

## 6. Hijack and mis-routing protection

Goal: nobody can use us to attack internal networks (SSRF), and events can never reach the wrong tenant/mode/endpoint.

### 6.1 URL validation at create/update time (fail fast, not sufficient alone)
- Parse with one parser (`parse_url` plus a strict re-check; reject if `FILTER_VALIDATE_URL` and `parse_url` disagree).
- Scheme: `https` only in live mode. Test mode additionally allows `http` (Stripe allows http for test mode) but still subject to the IP rules (so localhost is NOT allowed unless `config('billing.webhooks.allow_private_in_test')` is true for local development; default false; the test suite flips it with a fake HTTP client).
- No userinfo (`user:pass@`), no fragment, length <= 2048, host required, host lower-cased, IDN converted to punycode, trailing dot stripped.
- Port: 443 (or 80 test http) by default; allow 1024-65535 and 443/80/8443 only; reject others (22, 25, 3306, 6379...).
- Host must not be an IP literal in any notation (decimal `2130706433`, hex `0x7f000001`, octal, short `127.1`, bracketed IPv6, IPv4-mapped IPv6). Simplest safe rule: reject IP literals entirely in live mode. Reject `localhost`, `*.localhost`, `*.local`, `*.internal`, `*.lan`, `*.home.arpa`, single-label hosts, `metadata.google.internal`.
- Resolve DNS at validation: if any answer (A or AAAA) is in a blocked range, reject (best-effort UX; real enforcement is 6.2).

### 6.2 Enforcement at every delivery (the real guard, `WebhookUrlGuard`)
1. Re-run 6.1 syntactic checks on the stored URL.
2. Resolve the host ONCE (`dns_get_record` A + AAAA, or `gethostbynamel` + AAAA). No answers -> failure `connect`.
3. Check EVERY returned address against the denylist below. If any one is blocked, refuse the whole delivery (error `blocked_destination`); do not "pick the good one" (an attacker can serve mixed records).
4. Pin: connect to the validated IP only. With curl: `CURLOPT_RESOLVE => ["host:port:ip"]` (Laravel `Http::withOptions(['curl' => [CURLOPT_RESOLVE => [...]]])`). Keep the original hostname in the URL so Host header, SNI and certificate verification (`verify => true`, hostname check) still use the name. This defeats DNS rebinding (no second lookup between check and connect).
5. No redirects: `allow_redirects => false`; any 3xx = failed attempt (`redirect`). Do not follow `Location`, ever.
6. Protocol restriction: `CURLOPT_PROTOCOLS => CURLPROTO_HTTPS` (+HTTP in test) and `CURLOPT_REDIR_PROTOCOLS => 0`. Force TLS >= 1.2. Disable proxy env use (`proxy => ''`/`CURLOPT_PROXY => ''`) unless a configured egress proxy is intended.
7. Timeouts per 5.4; response read capped at 2 KB via stream or `CURLOPT_WRITEFUNCTION` abort.
8. Log `resolved_ip` on the attempt for audit.
9. Defense in depth outside the app: run the `webhooks` queue workers behind an egress firewall that blocks RFC1918/link-local/metadata (documented in README/hardening).

### 6.3 Blocked ranges (IPv4 and IPv6)
IPv4: `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10` (CGNAT), `127.0.0.0/8`, `169.254.0.0/16` (link-local, cloud metadata 169.254.169.254), `172.16.0.0/12`, `192.0.0.0/24`, `192.0.2.0/24`, `192.88.99.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, `198.51.100.0/24`, `203.0.113.0/24`, `224.0.0.0/4` (multicast), `240.0.0.0/4` (reserved), `255.255.255.255/32`. Also cloud metadata `100.100.100.200` (Alibaba) is inside CGNAT; `192.0.0.192` (Oracle) inside `192.0.0.0/24`.
IPv6: `::/128`, `::1/128`, `::ffff:0:0/96` (IPv4-mapped: unwrap and re-check the embedded IPv4, or just block), `64:ff9b::/96` (NAT64, unwrap/check or block), `100::/64` (discard), `2001::/23` (IETF protocol, includes Teredo `2001::/32`), `2001:db8::/32` (documentation), `2002::/16` (6to4: unwrap embedded IPv4), `fc00::/7` (ULA), `fe80::/10` (link-local), `fec0::/10` (deprecated site-local), `ff00::/8` (multicast), AWS metadata `fd00:ec2::254` (covered by `fc00::/7`).
Implementation: parse with `inet_pton`, compare as binary against CIDR masks (never string prefix matching, never rely on `FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE` alone as it misses CGNAT and some IPv6/mapped forms). Unit-test the table (one parametrized test).

### 6.4 Tenant and mode isolation (PLAN 2.6.3)
`DeliverWebhook` loads delivery, event and endpoint WITHOUT the tenancy global scope (job runs outside request context) and asserts before any network I/O:
`event.account_id === endpoint.account_id && event.livemode === endpoint.livemode && delivery.event_id === event.id && delivery.webhook_endpoint_id === endpoint.id && delivery.account_id === endpoint.account_id`.
On mismatch: mark delivery failed (`tenant_mismatch`), log at error level, send nothing. Fan-out query is already scoped by account+livemode; this guard catches bugs/tampering. Manual resend validates the endpoint belongs to the event's account+mode via the scoped model lookup before creating the delivery.

### 6.5 Endpoint ownership and tamper resistance
- Writing endpoints needs a secret key with `webhook_endpoints:write` (restricted keys can be denied); dashboard roles owner/admin/developer.
- Every create/update/delete/rotate/disable is audit logged with actor, IP, old/new URL host.
- URL change => new secret (a stolen API key that repoints an endpoint cannot also keep the receiver's old secret valid for a mis-addressed target; the legitimate receiver stops verifying and the owner notices). Rotation or URL change notifies account owners (M15 if enabled) and shows in dashboard.
- Disabled endpoints receive nothing, ever (checked at delivery time too).
- Secrets only stored encrypted, never logged, never in event snapshots, API responses (except one-time), request logs (redact `secret` in stored response bodies of the request log).
- Optional hardening (P2): `POST /v1/webhook_endpoints` triggers a verification ping that the receiver must answer 2xx with the signature validated by echoing a challenge; endpoint stays `disabled` (`pending_verification`) until it passes. Stripe does NOT do this; keep out of v1.

### 6.6 Stripe's own receiver-side guards (document for merchants)
Stripe publishes a fixed list of source IPs that receivers can allowlist (in addition to signature checks). We do the equivalent informationally: the egress IPs of the webhook workers are listed in `config('billing.webhooks.egress_ips')` and shown in the dashboard. No API endpoint for it in v1.

---

## 7. Event types we emit

(Derived from Stripe naming; PLAN section 4 is the master list. All include the resource snapshot in `data.object`; `*.updated` also carry `previous_attributes`.)

- Customers: `customer.created`, `customer.updated`, `customer.deleted`, `customer.discount.created|updated|deleted`
- Catalog: `product.created|updated|deleted`, `price.created|updated|deleted`, `coupon.created|updated|deleted`, `promotion_code.created|updated`, `tax_rate.created|updated`
- Subscriptions: `customer.subscription.created|updated|deleted|paused|resumed|trial_will_end` (`trial_will_end` fires 3 days before trial end, or immediately when a trial is ended early; consumers should check status before reminders)
- Schedules: `subscription_schedule.created|updated|released|canceled|completed|aborted|expiring`
- Invoices: `invoice.created|updated|finalized|finalization_failed|paid|payment_succeeded|payment_failed|payment_action_required|voided|marked_uncollectible|overdue|sent|upcoming|will_be_due|deleted|overpaid`, `invoice_payment.paid`, plus ours `invoice.payment_requested` (the "please charge" signal, with `attempt`, `next_request_at`)
- Invoice items: `invoiceitem.created|deleted`
- Credit notes: `credit_note.created|updated|voided`
- Usage: `billing.meter.created|updated|deactivated|reactivated`
- Payments: our `payment.succeeded|failed|requires_action`
- Test clocks: `test_helpers.test_clock.created|advancing|ready|advanced|internal_failure|deleted`
- Webhook: `webhook_endpoint.disabled`, plus `test.webhook`

Stripe emits `invoice.created` first and the account has about 1 hour to react before auto-finalization for subscription invoices (draft grace). Our engine finalizes immediately per PLAN 2.5 unless an account setting `invoice_draft_grace_minutes` is added (P2).

Event-pair behavior to copy: subscription creation yields `customer.subscription.created`, `invoice.created`, `invoice.finalized`, then (when paid) `invoice.paid`/`invoice.payment_succeeded` and `customer.subscription.updated` (status incomplete -> active), arriving in no guaranteed order. `invoice.paid` is the event to fulfil on; `invoice.payment_succeeded` is kept as an alias emitted together (same snapshot).

---

## 8. Edge cases and gotchas

- Duplicates: at-least-once delivery. Never assume once. Event id is the idempotency key.
- Ordering: not guaranteed; `created` has 1 s resolution and ties are common.
- Signature verification must use the raw request body; any framework that parses/re-encodes JSON first breaks the signature (Laravel: `$request->getContent()`).
- Retry produces a NEW `t` and signature but the same event body.
- `pending_webhooks` counts endpoints, not attempts; reaches 0 when all endpoints have succeeded or abandoned.
- Manual resend does not cancel automatic retries; a receiver must stay idempotent.
- Test mode vs live mode endpoints have separate secrets; a single URL registered in both modes = two endpoints.
- Deleting a customer/subscription/etc. still delivers its `*.deleted` event; the snapshot is the last state.
- Event snapshots are rendered once at creation; later API changes never rewrite stored events (we store `data` as JSON, not a pointer).
- Expiring secret with exactly-at-boundary timing: compare with `>` on `now` and sign with both if equal (be generous).
- Receiver responds 2xx after redirect-less 301? A 301/302/307/308 is a failure; document "register the final URL".
- `enabled_events` changes apply only to FUTURE events; pending deliveries of already-fanned-out events keep going.
- Endpoint disabled while a job is running: re-check status inside the job after acquiring the delivery lock.
- DNS: AAAA-only hosts work; if the host has both A and AAAA, validate all, connect via the first A (or the OS preference); if connect fails do NOT retry on another IP in the same attempt unless that IP was already validated (all were).
- Large clock skew on receivers causes rejects; docs recommend NTP; tolerance 300 s.
- A receiver that returns 2xx without processing is invisible to us; that is the receiver's problem.
- Idempotent event recording: engine retries must not record the same logical event twice (the transaction + unique `(source_key)` where useful, e.g. `invoice.payment_requested` attempt number).
- Do not put PII beyond what the resource already contains; no card/bank data exists in our model anyway.
- Backpressure: if the `webhooks` queue is behind, retries slip; delays are "at least" not "exactly".

---

## 9. Our adaptation (maps to docs/PLAN.md)

- Tenancy: `events`, `webhook_endpoints`, `webhook_deliveries`, `webhook_delivery_attempts` all carry `account_id` + `livemode` and use `BelongsToAccount`. The delivery job and fan-out run without `BillingContext`, so they use `withoutGlobalScopes()` explicitly and assert tenancy by hand (6.4). No Connect: `account`/`context`/`application`/`connect` fields dropped.
- No money movement: payment-related events are produced by merchant reports (`POST /v1/invoices/{id}/pay`, `/payment_failed`) or provider callbacks. We add `invoice.payment_requested` as the merchant's trigger to charge; it re-emits every `payment_request_interval_hours` during grace and dunning (PLAN 2.5). Each emission is a NEW event (new `evt_`), with `attempt` and `next_request_at` in the invoice snapshot extension (`data.object` plus top-level `data.payment_request: {attempt, next_request_at}` to avoid polluting the invoice object). Merchants dedupe by `(invoice.id, attempt)`.
- Stripe events not emitted because there is no card/charge model: `charge.*`, `payment_intent.*`, `setup_intent.*`, `payment_method.*`, `refund.*`, `payout.*`, `balance.*`, `customer.source.*`, Connect/Issuing/Terminal/Identity/Radar/Treasury families. `payment.*` replaces them.
- `api_version`: single constant; webhook endpoint creation accepts only that value and stores it (section 10.1).
- Rendering: `data.object` uses the same Resource classes as the API; `previous_attributes` computed by `EventRecorder` from the model's `getOriginal()` diff on `updated`.
- `request` object: filled from `BillingContext::requestId` and the current `Idempotency-Key` when the change came from an API call; null for scheduler/engine/dashboard.
- Security parity: signature `Billing-Signature` (not `Stripe-Signature`), tolerance 300 s, rotation up to 24 h with dual `v1`, retries up to 72 h live / 3 attempts test, auto-disable at 72 h of continuous failure with `webhook_endpoint.disabled`, plus the SSRF guard and tenant assertion above, which Stripe does not need to expose because it controls its own egress.
- Code placement: `app/Billing/Services/EventRecorder.php`, `app/Billing/Services/WebhookSigner.php`, `app/Billing/Support/WebhookUrlGuard.php`, `app/Billing/Jobs/FanOutEvent.php`, `app/Billing/Jobs/DeliverWebhook.php`, command `billing:webhooks:dispatch-due`, controllers `EventController`, `WebhookEndpointController`, `docs/webhooks.md` with PHP and Node verification snippets.
- Tests (lean): one `tests/Feature/Webhooks/WebhooksTest.php` covering create+sign+verify, retry/backoff with `travelTo` and `Http::fake`, secret rotation dual signature, auto-disable after 72 h, tenant mismatch refusal; one data-provider unit test for the blocked IP table and redirect/rebinding refusal.
- Out of scope for v1: thin events, event destinations (EventBridge/Event Grid), `api_version` per endpoint, endpoint-level metadata search, Stripe CLI-like `trigger`, verification ping.

---

## 10. Gap analysis against Stripe (2026-12)

Sources: docs.stripe.com/api/events/types was fetched for this pass (event names and their one-line definitions,
including "Selection required" types). The rest (webhooks guide, Event and WebhookEndpoint API pages) relies on the
earlier reading in this file and on prior knowledge.

### 10.1 Objects, API and delivery

| Stripe capability | Status | Notes |
|---|---|---|
| WebhookEndpoint CRUD, `enabled_events` with `*`, `description`, `metadata`, `status`, `url`, list | matches | Plus `family.*` selectors and `disabled_reason`. |
| `secret` shown once, secret rolling with overlap | matches | `rotate_secret` (0-24 h overlap, two `v1` signatures); URL change rolls it too. |
| `api_version` on the endpoint | added | Accepted on create (only the current version), returned on the object (`null` when not pinned). Not updatable, as in Stripe. One version exists, so it changes nothing in the payload yet. |
| Event object (`id`, `object`, `api_version`, `created`, `data.object`, `data.previous_attributes`, `livemode`, `pending_webhooks`, `request{id, idempotency_key}`, `type`) | matches | `account`/`context` skipped (no Connect). |
| Events API: retrieve, list with `type`, `types[]`, `created`, `delivery_success`; 30-day retention | matches | `type` also takes `family.*`. |
| Signature header with timestamp and several `v1` | matches | `Billing-Signature`; no `v0` test signature (useless to receivers). |
| Retries with backoff for up to 3 days | matches | Live: 1 min ... 12 h, 72 h window; test: 3 attempts. |
| Automatic disabling | matches | After a delivery's retries ran out (60-72 h of continuous failure); `webhook_endpoint.disabled` to the other endpoints. |
| Notification to the account about failing / disabled endpoints | added | Email + dashboard notification to owners, admins and developers: once per failing streak after `failing_notice_after_hours` (24), and on disable. |
| At-least-once, no ordering guarantee | matches | Documented in docs/webhooks.md. |
| Manual resend | matches | `POST /v1/events/{id}/resend`, `POST /v1/webhook_deliveries/{id}/resend`, dashboard. |
| Delivery attempt log in API and dashboard | matches | Stripe only has it in the dashboard; we also expose `webhook_delivery` + attempts. |
| Test events | matches | `POST /v1/webhook_endpoints/{id}/test` (`test.webhook`, that endpoint only). Stripe's CLI `trigger` creates real objects; test clocks cover that here. |
| "Selection required" event types | skipped | No type of ours is costly to build; `test.webhook` is the only one `*` never matches. |
| Thin events / event destinations (EventBridge, Event Grid), v2 events | skipped | Out of scope: plain HTTPS endpoints only. |
| Connect (`account`, `application`, `connect` endpoints) | skipped | No Connect; accounts are tenants. |

### 10.2 Event coverage

Stripe event types with an equivalent here, and how they stand. Families without an equivalent (charges,
payment intents, setup intents, sources, payouts, balance, Connect, Issuing, Terminal, Identity, Radar, Treasury,
`plan.*`) are skipped: there is no such object.

| Stripe type | Status | Notes |
|---|---|---|
| `customer.*`, `customer.discount.*`, `customer.tax_id.created/deleted` | matches | |
| `customer.tax_id.updated` | skipped | Tax ids are never verified or changed after creation. |
| `customer.subscription.*` (incl. `pending_update_*`, `trial_will_end`, `paused`, `resumed`) | matches | |
| `product.*`, `price.created/updated`, `coupon.*`, `promotion_code.*`, `tax_rate.*`, `tax.settings.updated` | matches | |
| `price.deleted` | skipped | Kept selectable; prices are never deleted here (archive instead), so it is never sent. |
| `subscription_schedule.created/updated/released/canceled/completed/aborted` | matches | |
| `subscription_schedule.expiring` | added | Was in the catalog, never sent: now 7 days before the last phase ends, once per end date. |
| `invoice.created/updated/finalized/paid/payment_succeeded/payment_failed/voided/marked_uncollectible/sent/upcoming/deleted/overdue` | matches | |
| `invoice.finalization_failed` | matches | Was sent but documented as reserved; documentation fixed. |
| `invoice.overpaid` | added | Was in the catalog, never sent: now after `invoice.paid` when `amount_overpaid > 0`. |
| `invoice.will_be_due` | added | `billing.collection.will_be_due_days` (3) before the due date of open `send_invoice` invoices. |
| `invoice_payment.paid` | added | One per recorded invoice payment (the `invoice_payment` ledger row). |
| `invoice.payment_attempt_required` | matches (as `invoice.payment_requested`) | Same meaning ("charge it yourself"); ours also carries the attempt schedule. No alias, so receivers do not act twice. |
| `invoice.payment_action_required` | open | Kept selectable, not sent yet. The signal comes from PaymentService (`payment.requires_action`), owned by the payments module. |
| `invoiceitem.created/deleted` | matches | Plus our `invoiceitem.updated`. |
| `credit_note.*`, `quote.*`, `checkout.session.*`, `payment_link.*`, `billing_portal.*` | matches | |
| `billing.meter.*`, `billing.credit_grant.*`, `billing.credit_balance_transaction.created` | matches | |
| `billing.alert.triggered` | skipped | No billing alerts object. |
| `entitlements.active_entitlement_summary.updated`, `account.updated` | matches | |
| `payment_method.attached/detached/updated` | matches | `automatically_updated` skipped (no card updater). |
| `refund.updated/failed` | matches | |
| `refund.created` | open | Not sent yet; belongs in PaymentService (payments module). |
| `reporting.report_run.*` | matches | `reporting.report_type.updated` skipped (fixed report types). |
| `test_helpers.test_clock.*` | matches | `internal_failure` was sent but missing from the catalog (not selectable); added. Plus our `advanced`. |

A test (`test_every_recorded_event_type_is_in_the_catalog`) now fails when a service records a type that is not in
`EventCatalog::TYPES`.
