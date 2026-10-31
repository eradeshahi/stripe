# PHP SDK (`sdk/php`)

A standalone Composer package (`billing-platform/sdk-php`, namespace `BillingPlatform\Sdk`, PHP 8.2+, `ext-curl` +
`ext-json` only) that wraps every `/v1` route. Usage, options, the resource table, pagination and the error classes are
documented in [sdk/php/README.md](../../sdk/php/README.md); this file records the design and how it is tested.
No application code, route, event or migration was added: the SDK is a client of the existing API.

## Layout

| Path | Role |
|---|---|
| `sdk/php/src/BillingClient.php` | auth, encoding, idempotency keys, retries, error mapping; `request()` is the generic entry point |
| `sdk/php/src/Service/` | one class per resource group, generated from the route list (`AbstractService` + factories for `checkout`, `billingPortal`, `billing`, `testHelpers`) |
| `sdk/php/src/Transport/` | `TransportInterface`, `CurlTransport`, `HttpRequest`, `HttpResponse` |
| `sdk/php/src/BillingObject.php`, `ListObject.php` | read-only `ArrayAccess` result objects, list objects with auto-paging |
| `sdk/php/src/Webhook.php` | `constructEvent`, `verifyHeader`, `generateHeader` |
| `sdk/php/src/Exception/` | typed exceptions |
| `sdk/php/autoload.php` | PSR-4 autoloader for installs without Composer |

## Design decisions

- **Zero dependencies.** A 100-line curl transport keeps the package installable anywhere; `TransportInterface` is the
  seam for Guzzle/PSR-18 adapters, fake transports and the in-process test transport.
- **Form encoding, Stripe style.** Bodies are `application/x-www-form-urlencoded` with bracket keys (`items[0][price]`,
  `expand[0]`), the format `docs/api.md` calls canonical; booleans are `true`/`false` and `null` is an empty value (which
  clears a field server-side). JSON would have kept types but made empty `metadata` ambiguous (`[]` vs `{}`).
- **Idempotency by default.** POST and DELETE get a generated UUID `Idempotency-Key` (the platform stores 2xx results for 24
  hours on both verbs), reused across retries. Retries are limited to requests the server can deduplicate: GET always,
  writes only with a key. Retried statuses: 429, 5xx except 501, `409 idempotency_key_in_use`, and network errors; backoff
  is `0.5s * 2^n` with 25% downward jitter capped at `maxRetryDelay` (8s), and `Retry-After` is a floor (capped at 60s).
- **Error mapping** is by envelope, not just status: `idempotency_error` (or an `idempotency_key*` code) wins, then 429, 401,
  403, then 404 or `resource_missing` (so the 400 `resource_missing` for an unknown referenced id is a `NotFoundException`
  too, with `getParam()` naming the parameter), `api_error`/5xx, and everything else `InvalidRequestException`
  (including `409 state_conflict`). `NotFoundException` extends `InvalidRequestException`, so catching the broader class
  keeps working.
- **`Billing-Version`.** The platform pins one `api_version` (shown on events) and ignores a request header, so the SDK
  sends `Billing-Version` only when the `apiVersion` option is set. It is forward compatible, not enforced today.
- **Result objects** are read-only (`$o->x`, `$o['x']`, `toArray()`, JSON); every nested associative array is an object,
  lists of items stay arrays. `ListObject` pages with `starting_after` (or `next_page` for search results) and keeps the
  original filters; lists nested in objects page through their `url`. `ending_before` is not auto-paged on purpose.
- **Webhook verification** copies `WebhookSigner::verify`: header split on `,`, `t` must be all digits, any `v1` may match
  (`hash_equals`), `abs(now - t) > tolerance` is rejected (both directions). The SDK adds `tolerance: null` to skip the
  clock check and a `$now` argument for deterministic tests. A body that verifies but is not an event (`id` + `type`) raises
  `InvalidPayloadException`.
- **Differences from stripe-php**: list methods are `all()` as there, but result objects are read-only (no `save()`), a
  subscription is ended with `cancel()` (DELETE), and invoice payment reporting is `pay()` / `paymentFailed()`, which have no
  Stripe equivalent because no money moves.

## Tests

| Suite | Command | Covers |
|---|---|---|
| SDK unit tests (`sdk/php/tests/Unit`) | `vendor/bin/phpunit -c sdk/php/phpunit.xml` | request building and encoding, idempotency keys, retries and backoff, every error mapping, pagination, result objects, webhook verification (rotation, tolerance, tamper), one request per service method |
| `tests/Feature/Sdk/SdkIntegrationTest` | `php artisan test --filter=SdkIntegration` | the SDK against the real app through `KernelTransport` (in-process HTTP kernel): create customer, product, price, subscription, receive and verify the signed `invoice.payment_requested` webhook, `invoices->pay`, list and auto-page events, verify the `invoice.paid` delivery, secret rotation with two `v1` signatures, typed errors, restricted keys, idempotent replay |
| `tests/Feature/Sdk/SdkRouteParityTest` | `php artisan test --filter=SdkRouteParity` | every `/v1` route has an SDK method and vice versa (`sdk/php/tests/Support/RouteManifest.php`); adding an API route without an SDK method fails this test |

The SDK suite uses a `FakeTransport` (queued responses, recorded requests) and needs only PHPUnit, so it runs from the main
vendor directory without Composer in `sdk/php`.

## Maintaining it

Adding an API route: add the method to the matching `src/Service/*Service.php` and one line to `RouteManifest::cases()`; the
parity test tells you when one of the two is missing.
