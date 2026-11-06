<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\Exception\ApiConnectionException;
use BillingPlatform\Sdk\Exception\ApiException;
use BillingPlatform\Sdk\Exception\InvalidRequestException;
use BillingPlatform\Sdk\Exception\RateLimitException;
use BillingPlatform\Sdk\Tests\Support\FakeTransport;
use BillingPlatform\Sdk\Transport\HttpResponse;
use PHPUnit\Framework\TestCase;

class RetryTest extends TestCase
{
    /** @var list<float> */
    private array $sleeps = [];

    private function client(FakeTransport $transport, array $options = []): BillingClient
    {
        $this->sleeps = [];

        return new BillingClient('sk_test_abc', 'https://billing.test', [
            'transport' => $transport,
            'sleeper' => function (float $seconds): void {
                $this->sleeps[] = $seconds;
            },
        ] + $options);
    }

    private function ok(): HttpResponse
    {
        return FakeTransport::json(['id' => 'cus_1', 'object' => 'customer']);
    }

    public function test_a_post_is_retried_on_5xx_and_network_errors_with_the_same_idempotency_key_and_growing_backoff(): void
    {
        $http = new FakeTransport(
            new ApiConnectionException('timeout'),
            FakeTransport::error(503, 'api_error', null),
            $this->ok(),
        );

        $customer = $this->client($http, ['maxRetries' => 3])->customers->create(['email' => 'a@b.c']);

        $this->assertSame('cus_1', $customer->id);
        $this->assertCount(3, $http->requests);
        $this->assertCount(1, array_unique(array_map(fn ($r) => $r->header('Idempotency-Key'), $http->requests)));
        $this->assertCount(2, $this->sleeps);
        $this->assertGreaterThan(0.3, $this->sleeps[0]);
        $this->assertLessThanOrEqual(0.5, $this->sleeps[0]);
        $this->assertGreaterThan($this->sleeps[0], $this->sleeps[1]);
    }

    public function test_429_honours_retry_after_and_surfaces_it_when_retries_run_out(): void
    {
        $limited = fn () => FakeTransport::error(429, 'invalid_request_error', 'rate_limit', 'slow down', ['Retry-After' => '3']);

        $http = new FakeTransport($limited(), FakeTransport::json(['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/customers']));
        $this->client($http)->customers->all();
        $this->assertGreaterThanOrEqual(3.0, $this->sleeps[0]);

        $http = new FakeTransport($limited(), $limited(), $limited());
        try {
            $this->client($http, ['maxRetries' => 2])->customers->all();
            $this->fail('rate limit not raised');
        } catch (RateLimitException $e) {
            $this->assertSame(3, $e->getRetryAfter());
            $this->assertSame(429, $e->getHttpStatus());
            $this->assertCount(3, $http->requests);
        }
    }

    public function test_network_failure_is_raised_after_the_last_retry(): void
    {
        $http = new FakeTransport(new ApiConnectionException('a'), new ApiConnectionException('b'), new ApiConnectionException('c'));

        $this->expectException(ApiConnectionException::class);
        $this->expectExceptionMessage('c');
        $this->client($http, ['maxRetries' => 2])->customers->all();
    }

    public function test_a_write_without_an_idempotency_key_is_never_retried(): void
    {
        $http = new FakeTransport(FakeTransport::error(500, 'api_error', null), $this->ok());

        try {
            $this->client($http, ['autoIdempotency' => false])->customers->create([]);
            $this->fail('server error not raised');
        } catch (ApiException) {
            $this->assertCount(1, $http->requests);
        }

        $http = new FakeTransport(FakeTransport::error(500, 'api_error', null), $this->ok());
        $this->client($http, ['autoIdempotency' => false])->customers->create([], ['idempotency_key' => 'k1']);
        $this->assertCount(2, $http->requests);
    }

    public function test_client_errors_and_max_retries_zero_do_not_retry(): void
    {
        $http = new FakeTransport(FakeTransport::error(400, 'invalid_request_error', 'parameter_invalid'), $this->ok());
        try {
            $this->client($http)->customers->create([]);
            $this->fail('400 not raised');
        } catch (InvalidRequestException) {
            $this->assertCount(1, $http->requests);
        }

        $http = new FakeTransport(FakeTransport::error(502, 'api_error', null), $this->ok());
        try {
            $this->client($http, ['maxRetries' => 0])->customers->all();
            $this->fail('502 not raised');
        } catch (ApiException) {
            $this->assertCount(1, $http->requests);
            $this->assertSame([], $this->sleeps);
        }
    }

    public function test_an_idempotency_key_still_in_flight_is_retried(): void
    {
        $http = new FakeTransport(FakeTransport::error(409, 'idempotency_error', 'idempotency_key_in_use'), $this->ok());

        $this->client($http)->customers->create([]);

        $this->assertCount(2, $http->requests);
    }
}
