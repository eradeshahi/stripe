<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\Exception\ApiErrorException;
use BillingPlatform\Sdk\Exception\ApiException;
use BillingPlatform\Sdk\Exception\AuthenticationException;
use BillingPlatform\Sdk\Exception\IdempotencyException;
use BillingPlatform\Sdk\Exception\InvalidRequestException;
use BillingPlatform\Sdk\Exception\NotFoundException;
use BillingPlatform\Sdk\Exception\PermissionException;
use BillingPlatform\Sdk\Exception\RateLimitException;
use BillingPlatform\Sdk\Tests\Support\FakeTransport;
use BillingPlatform\Sdk\Transport\HttpResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ErrorTest extends TestCase
{
    /** @return array<string, array{int, string, string|null, class-string<ApiErrorException>}> */
    public static function envelopes(): array
    {
        return [
            'parameter invalid' => [400, 'invalid_request_error', 'parameter_invalid', InvalidRequestException::class],
            'unknown parameter' => [400, 'invalid_request_error', 'parameter_unknown', InvalidRequestException::class],
            'state conflict' => [409, 'invalid_request_error', 'state_conflict', InvalidRequestException::class],
            'api key missing' => [401, 'invalid_request_error', 'api_key_missing', AuthenticationException::class],
            'api key expired' => [401, 'invalid_request_error', 'api_key_expired', AuthenticationException::class],
            'permission denied' => [403, 'invalid_request_error', 'api_key_permission_denied', PermissionException::class],
            'missing path id' => [404, 'invalid_request_error', 'resource_missing', NotFoundException::class],
            'missing referenced id' => [400, 'invalid_request_error', 'resource_missing', NotFoundException::class],
            'unknown url' => [404, 'invalid_request_error', 'url_invalid', NotFoundException::class],
            'idempotency mismatch' => [400, 'idempotency_error', 'idempotency_key_mismatch', IdempotencyException::class],
            'idempotency in use' => [409, 'idempotency_error', 'idempotency_key_in_use', IdempotencyException::class],
            'rate limit' => [429, 'invalid_request_error', 'rate_limit', RateLimitException::class],
            'server error' => [500, 'api_error', null, ApiException::class],
        ];
    }

    /** @param  class-string<ApiErrorException>  $class */
    #[DataProvider('envelopes')]
    public function test_the_error_envelope_maps_to_a_typed_exception(int $status, string $type, ?string $code, string $class): void
    {
        $http = new FakeTransport(FakeTransport::error($status, $type, $code, 'It failed.', ['Request-Id' => 'req_9']));
        $client = new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http, 'maxRetries' => 0]);

        try {
            $client->customers->retrieve('cus_1');
            $this->fail('no exception');
        } catch (ApiErrorException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($status, $e->getHttpStatus());
            $this->assertSame($type, $e->getErrorType());
            $this->assertSame($code, $e->getErrorCode());
            $this->assertSame('It failed.', $e->getMessage());
            $this->assertSame('req_9', $e->getRequestId());
            $this->assertSame('It failed.', $e->getJsonBody()['error']['message']);
        }
    }

    public function test_param_is_exposed_and_not_found_is_an_invalid_request(): void
    {
        $body = ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such price', 'param' => 'items.0.price']];
        $client = new BillingClient('sk_test_a', 'https://x.test', ['transport' => new FakeTransport(FakeTransport::json($body, 400))]);

        try {
            $client->subscriptions->create([]);
            $this->fail('no exception');
        } catch (InvalidRequestException $e) {
            $this->assertInstanceOf(NotFoundException::class, $e);
            $this->assertSame('items.0.price', $e->getParam());
        }
    }

    public function test_unparseable_responses_still_raise_typed_errors(): void
    {
        $client = fn (HttpResponse $response) => new BillingClient('sk_test_a', 'https://x.test', ['transport' => new FakeTransport($response), 'maxRetries' => 0]);

        foreach ([
            [new HttpResponse(502, [], '<html>Bad gateway</html>'), ApiException::class],
            [new HttpResponse(401, [], ''), AuthenticationException::class],
            [new HttpResponse(200, [], 'not json'), ApiException::class],
        ] as [$response, $class]) {
            try {
                $client($response)->customers->all();
                $this->fail('no exception');
            } catch (ApiErrorException $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
