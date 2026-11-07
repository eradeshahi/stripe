<?php

namespace BillingPlatform\Sdk;

use BillingPlatform\Sdk\Exception\ApiConnectionException;
use BillingPlatform\Sdk\Exception\ApiErrorException;
use BillingPlatform\Sdk\Exception\ApiException;
use BillingPlatform\Sdk\Exception\AuthenticationException;
use BillingPlatform\Sdk\Exception\IdempotencyException;
use BillingPlatform\Sdk\Exception\InvalidRequestException;
use BillingPlatform\Sdk\Exception\NotFoundException;
use BillingPlatform\Sdk\Exception\PermissionException;
use BillingPlatform\Sdk\Exception\RateLimitException;
use BillingPlatform\Sdk\Service\CoreServiceFactory;
use BillingPlatform\Sdk\Transport\CurlTransport;
use BillingPlatform\Sdk\Transport\HttpRequest;
use BillingPlatform\Sdk\Transport\HttpResponse;
use BillingPlatform\Sdk\Transport\TransportInterface;
use BillingPlatform\Sdk\Util\Encoder;
use InvalidArgumentException;

/**
 * @property-read Service\CustomerService $customers
 * @property-read Service\ProductService $products
 * @property-read Service\PriceService $prices
 * @property-read Service\CouponService $coupons
 * @property-read Service\PromotionCodeService $promotionCodes
 * @property-read Service\TaxRateService $taxRates
 * @property-read Service\SubscriptionService $subscriptions
 * @property-read Service\SubscriptionItemService $subscriptionItems
 * @property-read Service\SubscriptionScheduleService $subscriptionSchedules
 * @property-read Service\QuoteService $quotes
 * @property-read Service\InvoiceService $invoices
 * @property-read Service\InvoicePaymentService $invoicePayments
 * @property-read Service\InvoiceItemService $invoiceItems
 * @property-read Service\CreditNoteService $creditNotes
 * @property-read Service\PaymentGatewayService $paymentGateways
 * @property-read Service\PaymentMethodService $paymentMethods
 * @property-read Service\PaymentService $payments
 * @property-read Service\RefundService $refunds
 * @property-read Service\EventService $events
 * @property-read Service\WebhookEndpointService $webhookEndpoints
 * @property-read Service\BillingSettingsService $billingSettings
 * @property-read Service\AccountService $account
 * @property-read Service\PaymentLinkService $paymentLinks
 * @property-read Service\PricingTableService $pricingTables
 * @property-read Service\Checkout\CheckoutServiceFactory $checkout
 * @property-read Service\BillingPortal\BillingPortalServiceFactory $billingPortal
 * @property-read Service\Billing\BillingServiceFactory $billing
 * @property-read Service\Entitlements\EntitlementsServiceFactory $entitlements
 * @property-read Service\Reporting\ReportingServiceFactory $reporting
 * @property-read Service\Tax\TaxServiceFactory $tax
 * @property-read Service\TestHelpers\TestHelpersServiceFactory $testHelpers
 */
class BillingClient
{
    public const VERSION = '1.0.0';

    private const OPTIONS = ['timeout', 'connectTimeout', 'maxRetries', 'autoIdempotency', 'apiVersion', 'transport', 'curlOptions', 'sleeper', 'maxRetryDelay'];

    private const REQUEST_OPTIONS = ['idempotency_key', 'api_key', 'api_version', 'headers', 'timeout', 'max_retries'];

    /** Retry-After is honoured up to this many seconds. */
    private const RETRY_AFTER_CAP = 60;

    private readonly string $baseUrl;

    /** @var array{timeout: float, connectTimeout: float, maxRetries: int, autoIdempotency: bool, apiVersion: ?string, maxRetryDelay: float} */
    private readonly array $options;

    private readonly TransportInterface $transport;

    /** @var callable(float): void */
    private $sleeper;

    private ?CoreServiceFactory $services = null;

    /**
     * @param  string  $baseUrl  server root, e.g. https://billing.example.com (a trailing /v1 is tolerated)
     * @param  array<string, mixed>  $options
     *                                         timeout (30), connectTimeout (10): seconds per attempt.
     *                                         maxRetries (2): extra attempts on network errors, 429 and 5xx, for GET and for writes with an idempotency key.
     *                                         autoIdempotency (true): generate an Idempotency-Key for POST and DELETE.
     *                                         apiVersion: sent as Billing-Version when set. maxRetryDelay (8): backoff cap in seconds.
     *                                         transport: a TransportInterface (default curl). curlOptions: CURLOPT_* map for the default transport.
     *                                         sleeper: callable(float $seconds) used between retries instead of usleep.
     */
    public function __construct(private readonly string $apiKey, string $baseUrl, array $options = [])
    {
        if ($apiKey === '') {
            throw new InvalidArgumentException('An API key is required.');
        }

        if (! preg_match('#^https?://#i', $baseUrl)) {
            throw new InvalidArgumentException('The base URL must start with http:// or https://.');
        }

        if ($unknown = array_diff(array_keys($options), self::OPTIONS)) {
            throw new InvalidArgumentException('Unknown client option: '.implode(', ', $unknown).'.');
        }

        $this->baseUrl = preg_replace('#(/v1)?/*$#', '', $baseUrl);
        $this->transport = $options['transport'] ?? new CurlTransport($options['curlOptions'] ?? []);
        $this->sleeper = $options['sleeper'] ?? static fn (float $seconds) => usleep((int) ($seconds * 1_000_000));
        $this->options = [
            'timeout' => (float) ($options['timeout'] ?? 30),
            'connectTimeout' => (float) ($options['connectTimeout'] ?? 10),
            'maxRetries' => max(0, (int) ($options['maxRetries'] ?? 2)),
            'autoIdempotency' => (bool) ($options['autoIdempotency'] ?? true),
            'apiVersion' => $options['apiVersion'] ?? null,
            'maxRetryDelay' => (float) ($options['maxRetryDelay'] ?? 8),
        ];
    }

    public function __get(string $name): mixed
    {
        return ($this->services ??= new CoreServiceFactory($this))->__get($name);
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Send any request and hydrate the answer. `$path` starts with /v1. GET params go in the query string,
     * POST and DELETE params in a form body.
     *
     * Per-request `$opts`: idempotency_key, api_key, api_version, headers (array), timeout, max_retries.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function request(string $method, string $path, array $params = [], array $opts = []): BillingObject
    {
        if ($unknown = array_diff(array_keys($opts), self::REQUEST_OPTIONS)) {
            throw new InvalidArgumentException('Unknown request option: '.implode(', ', $unknown).'.');
        }

        $method = strtoupper($method);
        $response = $this->send($method, $path, $params, $opts);
        $data = json_decode($response->body);

        if (! $data instanceof \stdClass) {
            throw $this->error($response, 'The API returned a response that is not a JSON object.');
        }

        // Nested lists page with the same key and headers, never with this call's idempotency key.
        unset($opts['idempotency_key']);
        $object = BillingObject::constructFromJson($data, $this, $response, $opts);

        if ($object instanceof ListObject && $method === 'GET') {
            $object->setRequest($this, $path, $params, $opts);
        }

        return $object;
    }

    /**
     * Send a GET and return the raw body, for endpoints that answer with a file (such as a quote PDF).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function requestRaw(string $path, array $params = [], array $opts = []): string
    {
        if ($unknown = array_diff(array_keys($opts), self::REQUEST_OPTIONS)) {
            throw new InvalidArgumentException('Unknown request option: '.implode(', ', $unknown).'.');
        }

        return $this->send('GET', $path, $params, $opts)->body;
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    private function send(string $method, string $path, array $params, array $opts): HttpResponse
    {
        $headers = [
            'Authorization' => 'Bearer '.($opts['api_key'] ?? $this->apiKey),
            'Accept' => 'application/json',
            'User-Agent' => 'BillingPlatform-PHP/'.self::VERSION.' (PHP '.PHP_VERSION.')',
        ];

        if ($version = $opts['api_version'] ?? $this->options['apiVersion']) {
            $headers['Billing-Version'] = $version;
        }

        $mutating = in_array($method, ['POST', 'DELETE'], true);
        $key = $opts['idempotency_key'] ?? ($mutating && $this->options['autoIdempotency'] ? self::uuid() : null);

        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }

        $encoded = Encoder::encode($params);
        $url = $this->baseUrl.$path;
        $body = null;

        if ($method === 'GET') {
            $url .= $encoded === '' ? '' : (str_contains($path, '?') ? '&' : '?').$encoded;
        } elseif ($encoded !== '') {
            $body = $encoded;
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }

        $request = new HttpRequest(
            $method,
            $url,
            array_replace($headers, $opts['headers'] ?? []),
            $body,
            (float) ($opts['timeout'] ?? $this->options['timeout']),
            $this->options['connectTimeout'],
        );

        // A write may only be repeated when the server can recognise it by its idempotency key.
        $retryable = $method === 'GET' || $key !== null;
        $maxRetries = (int) ($opts['max_retries'] ?? $this->options['maxRetries']);

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->transport->send($request);
            } catch (ApiConnectionException $e) {
                if ($retryable && $attempt < $maxRetries) {
                    ($this->sleeper)($this->delay($attempt, null));

                    continue;
                }

                throw $e;
            }

            if ($response->successful()) {
                return $response;
            }

            if ($retryable && $attempt < $maxRetries && $this->shouldRetry($response)) {
                ($this->sleeper)($this->delay($attempt, $response));

                continue;
            }

            throw $this->error($response);
        }
    }

    private function shouldRetry(HttpResponse $response): bool
    {
        if ($response->status === 429 || ($response->status >= 500 && $response->status !== 501)) {
            return true;
        }

        return $response->status === 409 && ($this->errorBody($response)['code'] ?? null) === 'idempotency_key_in_use';
    }

    /** Exponential backoff with jitter; a Retry-After from the API is a floor. */
    private function delay(int $attempt, ?HttpResponse $response): float
    {
        $backoff = min($this->options['maxRetryDelay'], 0.5 * (2 ** $attempt));
        $backoff *= 0.75 + (mt_rand() / mt_getrandmax()) * 0.25;
        $retryAfter = $response?->header('retry-after');

        if ($retryAfter !== null && ctype_digit($retryAfter)) {
            return max($backoff, min((float) $retryAfter, self::RETRY_AFTER_CAP));
        }

        return $backoff;
    }

    /** @return array<string, mixed> */
    private function errorBody(HttpResponse $response): array
    {
        $decoded = json_decode($response->body, true);

        return is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
    }

    private function error(HttpResponse $response, ?string $fallback = null): ApiErrorException
    {
        $decoded = json_decode($response->body, true);
        $error = $this->errorBody($response);
        $type = isset($error['type']) ? (string) $error['type'] : null;
        $code = isset($error['code']) ? (string) $error['code'] : null;
        $message = (string) ($error['message'] ?? $fallback ?? "The API returned HTTP {$response->status} without an error message.");
        $args = [
            $message,
            $response->status,
            $type,
            $code,
            isset($error['param']) ? (string) $error['param'] : null,
            $response->headers,
            $response->body,
            is_array($decoded) ? $decoded : null,
        ];

        return match (true) {
            $response->successful() || ($error === [] && $response->status >= 500) => new ApiException(...$args),
            $type === 'idempotency_error' || str_starts_with((string) $code, 'idempotency_key') => new IdempotencyException(...$args),
            $response->status === 429 => new RateLimitException(...$args),
            $response->status === 401 => new AuthenticationException(...$args),
            $response->status === 403 => new PermissionException(...$args),
            $response->status === 404 || $code === 'resource_missing' => new NotFoundException(...$args),
            $type === 'api_error' || $response->status >= 500 => new ApiException(...$args),
            default => new InvalidRequestException(...$args),
        };
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
