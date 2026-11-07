# Billing Platform PHP SDK

A small PHP client for the Billing Platform API (`/v1`, Stripe Billing-style, **no money movement**: you charge
customers yourself and report the result). PHP 8.2+, only `ext-curl` and `ext-json`, no Composer dependencies.

```bash
composer require billing-platform/sdk-php      # once the package is published or added as a path repository
# or, without Composer:
require_once '/path/to/sdk/php/autoload.php';
```

## Quickstart

```php
use BillingPlatform\Sdk\BillingClient;

$billing = new BillingClient('sk_test_...', 'https://billing.example.com');

$customer = $billing->customers->create(['email' => 'jenny@example.com', 'name' => 'Jenny Rosen']);
$product  = $billing->products->create(['name' => 'Pro plan']);
$price    = $billing->prices->create([
    'product' => $product->id, 'currency' => 'usd', 'unit_amount' => 2900, 'recurring' => ['interval' => 'month'],
]);

// charge_automatically: the platform asks YOU to charge (invoice.payment_requested) and you report back.
$subscription = $billing->subscriptions->create([
    'customer' => $customer->id,
    'items' => [['price' => $price->id, 'quantity' => 1]],
    'collection_method' => 'charge_automatically',
    'expand' => ['latest_invoice'],
]);
echo $subscription->status;                 // "incomplete" until the first invoice is reported paid
echo $subscription->latest_invoice->id;     // in_...
```

### Handle `invoice.payment_requested` and report the payment

Register an endpoint once (the `secret` is only returned on create, `rotate_secret` and URL change; store it):

```php
$endpoint = $billing->webhookEndpoints->create([
    'url' => 'https://shop.example.com/billing/webhook',
    'enabled_events' => ['invoice.payment_requested', 'invoice.paid', 'customer.subscription.*'],
]);
$secret = $endpoint->secret;                // whsec_...
```

Your receiver verifies the signature against the **raw** body, charges, and reports the outcome:

```php
use BillingPlatform\Sdk\Exception\SignatureVerificationException;
use BillingPlatform\Sdk\Webhook;

$payload = file_get_contents('php://input');
$header  = $_SERVER['HTTP_BILLING_SIGNATURE'] ?? '';

try {
    $event = Webhook::constructEvent($payload, $header, $secret);   // tolerance defaults to 300 seconds
} catch (SignatureVerificationException) {
    http_response_code(400);
    exit;
}

if ($event->type === 'invoice.payment_requested') {
    $invoice = $event->data->object;
    // Deduplicate on $invoice->payment_request->dedupe_key ("<invoice id>:<attempt>"), then charge your own way.
    if (chargeCustomer($invoice->customer, $invoice->amount_due, $invoice->currency, $chargeId)) {
        $billing->invoices->pay($invoice->id, ['payment_reference' => $chargeId]);
    } else {
        $billing->invoices->paymentFailed($invoice->id, ['failure_code' => 'card_declined', 'failure_message' => 'Card declined']);
    }
}

http_response_code(200);
```

`Webhook::constructEvent()` implements the platform's exact scheme
(`Billing-Signature: t=<unix>,v1=<hex hmac_sha256("<t>.<body>", whsec_...)>[,v1=<previous secret>]`): the timestamp must
be within the tolerance in both directions, the comparison is constant time, and while a secret rotation overlaps the
header carries one `v1` per active secret, so any match is accepted (use either the old or the new secret). Pass
`tolerance: null` to skip the timestamp check. `Webhook::generateHeader($payload, $secret)` builds a valid header for
tests of your own receiver.

## Client options

```php
new BillingClient($apiKey, $baseUrl, [
    'timeout' => 30,            // seconds per attempt
    'connectTimeout' => 10,
    'maxRetries' => 2,          // extra attempts; 0 disables retrying
    'autoIdempotency' => true,  // generate an Idempotency-Key for POST and DELETE
    'apiVersion' => null,       // sent as the Billing-Version header when set
    'maxRetryDelay' => 8,       // backoff cap in seconds
    'transport' => null,        // your own BillingPlatform\Sdk\Transport\TransportInterface
    'curlOptions' => [],        // CURLOPT_* map for the default transport (proxy, CA bundle, ...)
]);
```

Per request, pass options as the last argument: `idempotency_key`, `api_key`, `api_version`, `headers`, `timeout`,
`max_retries` (any other key throws `InvalidArgumentException`).

```php
$billing->customers->create(['email' => 'a@b.c'], ['idempotency_key' => 'order-1042']);
```

- **Idempotency.** Every POST and DELETE carries an `Idempotency-Key` (yours, or a generated UUID reused across the
  retries of that call), so a retried write is applied once. Same key with different parameters raises
  `IdempotencyException`.
- **Retries.** Network errors, `429`, `5xx` (except 501) and `409 idempotency_key_in_use` are retried with exponential
  backoff and jitter (0.5s, 1s, 2s, ... capped by `maxRetryDelay`); a `Retry-After` header is honoured (up to 60s).
  GET is always retried; POST and DELETE only when an idempotency key is present (it is, unless you turned
  `autoIdempotency` off and passed no key). Other `4xx` are never retried.
- **Encoding.** Parameters are form-encoded the Stripe way (`address[city]`, `items[0][price]`, `expand[0]`);
  booleans become `true`/`false`, `null` or `''` unsets a field, `DateTimeInterface` becomes a unix timestamp.
  `GET` parameters go in the query string.

## Resources

Every `/v1` route has a method (a test fails when the API gains a route the SDK lacks). Methods take path ids first,
then `array $params = []`, then `array $opts = []`, and return a `BillingObject` (lists: `ListObject`).

| Property | Methods |
|---|---|
| `customers` | `all` `search` `retrieve` `create` `update` `delete` `deleteDiscount`, `allBalanceTransactions` `retrieveBalanceTransaction` `createBalanceTransaction` `updateBalanceTransaction`, `allTaxIds` `retrieveTaxId` `createTaxId` `deleteTaxId` |
| `products` | `all` `search` `retrieve` `create` `update` `delete` |
| `prices` | `all` `search` `retrieve` `create` `update` |
| `coupons` | `all` `retrieve` `create` `update` `delete` |
| `promotionCodes` | `all` `retrieve` `create` `update` |
| `taxRates` | `all` `retrieve` `create` `update` |
| `subscriptions` | `all` `search` `retrieve` `create` `update` `cancel` `pause` `resume` `deleteDiscount` |
| `subscriptionItems` | `all` `retrieve` `create` `update` `delete` `createUsageRecord` `allUsageRecordSummaries` |
| `subscriptionSchedules` | `all` `retrieve` `create` `update` `release` `cancel` |
| `invoices` | `all` `retrieve` `create` `update` `delete` `finalize` `pay` `paymentFailed` `requestPayment` `send` `void` `markUncollectible` `upcoming` `createPreview` `allLines` `updateLine` `addLines` `updateLines` `removeLines` |
| `invoicePayments` | `all` `retrieve` |
| `invoiceItems` | `all` `retrieve` `create` `update` `delete` |
| `creditNotes` | `all` `retrieve` `create` `update` `void` `preview` `previewLines` `allLines` |
| `payments` | `all` `retrieve` `create` |
| `refunds` | `all($paymentId)` `retrieve($paymentId, $id)` `create($paymentId, ...)` `update($paymentId, $id, ...)` |
| `events` | `all` `retrieve` `resend` |
| `webhookEndpoints` | `all` `retrieve` `create` `update` `delete` `rotateSecret` `test` `allDeliveries` `retrieveDelivery` `resendDelivery` |
| `billingSettings` | `retrieve` `update` |
| `account` | `retrieve` |
| `checkout->sessions` | `all` `retrieve` `create` `expire` `allLineItems` |
| `billingPortal->sessions` / `->configurations` | `create` / `all` `retrieve` `create` `update` |
| `billing->meters` | `all` `retrieve` `create` `update` `deactivate` `reactivate` `allEventSummaries` |
| `billing->meterEvents` / `->meterEventAdjustments` | `create` |
| `testHelpers->testClocks` | `all` `retrieve` `create` `advance` `delete` (test mode only) |

`invoices->finalizeInvoice()`, `sendInvoice()`, `voidInvoice()` and `creditNotes->voidCreditNote()` are aliases with the
stripe-php names. For anything else: `$billing->request('POST', '/v1/some/path', $params, $opts)`.

### Results

```php
$customer['email'];  $customer->email;  $customer->address->city;  $customer->metadata['crm'] ?? null;
$customer->toArray();  (string) $customer;  $customer->getLastResponse()->requestId();
```

Objects are read-only. Deleted objects come back as `{id, object, deleted: true}`.

### Pagination

```php
foreach ($billing->invoices->all(['customer' => $customer->id, 'limit' => 100])->autoPagingIterator() as $invoice) {
    // every page is fetched lazily with starting_after; filters and limit are kept
}

$page = $billing->events->all(['type' => 'invoice.*']);   // one page: iterate it, ->hasMore(), ->nextPage()
```

Search results (`search`) page through `next_page` the same way. Auto-paging only walks forward (`ending_before` is
rejected). Lists nested in an object (`$subscription->items`) page through their own `url`.

## Errors

All exceptions extend `BillingPlatform\Sdk\Exception\BillingException`. API errors extend `ApiErrorException`
(`getHttpStatus()`, `getErrorType()`, `getErrorCode()`, `getParam()`, `getRequestId()`, `getJsonBody()`):

| Exception | When |
|---|---|
| `InvalidRequestException` | `400`, `409 state_conflict`, any `invalid_request_error` |
| `NotFoundException` (extends `InvalidRequestException`) | `resource_missing` (a path id, or an unknown referenced id in a parameter) and unknown URLs |
| `AuthenticationException` | `401` (`api_key_missing`, `api_key_invalid`, `api_key_expired`) |
| `PermissionException` | `403` (restricted key without the scope) |
| `RateLimitException` | `429`; `getRetryAfter()` returns the `Retry-After` seconds |
| `IdempotencyException` | `idempotency_error`: key mismatch, invalid key, still in flight |
| `ApiException` | `5xx` and responses that are not valid JSON |
| `ApiConnectionException` | no HTTP response at all (DNS, connect, TLS, timeout); not an `ApiErrorException` |
| `SignatureVerificationException`, `InvalidPayloadException` | `Webhook::constructEvent()` |

```php
try {
    $billing->invoices->pay($id, ['payment_reference' => $chargeId]);
} catch (NotFoundException) {
    // unknown invoice
} catch (InvalidRequestException $e) {
    // e.g. $e->getErrorCode() === 'state_conflict' (already paid or void)
}
```

## Testing your integration

Inject a transport to avoid the network:

```php
$billing = new BillingClient('sk_test_x', 'https://billing.test', ['transport' => new MyFakeTransport()]);
```

`TransportInterface::send(HttpRequest): HttpResponse` is the only seam. The SDK's own suite lives in `tests/` and runs
with `vendor/bin/phpunit -c sdk/php/phpunit.xml` from the application root (or `composer test` inside `sdk/php`).
