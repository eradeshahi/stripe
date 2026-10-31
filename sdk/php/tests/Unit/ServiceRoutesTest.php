<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Tests\Support\FakeTransport;
use BillingPlatform\Sdk\Tests\Support\RouteManifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServiceRoutesTest extends TestCase
{
    /** @return iterable<string, array{string, string, callable}> */
    public static function operations(): iterable
    {
        foreach (RouteManifest::cases() as [$method, $path, $call]) {
            yield "{$method} {$path}" => [$method, $path, $call];
        }
    }

    #[DataProvider('operations')]
    public function test_each_service_method_sends_its_route(string $method, string $path, callable $call): void
    {
        $http = new FakeTransport(FakeTransport::json(['object' => 'list', 'data' => [], 'has_more' => false, 'url' => $path]));

        $result = $call(new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]));

        $this->assertCount(1, $http->requests);
        $this->assertSame($method, $http->last()->method);
        $this->assertSame($path, parse_url($http->last()->url, PHP_URL_PATH));
        $this->assertNotNull($result);
        $this->assertSame(in_array($method, ['POST', 'DELETE'], true), $http->last()->header('Idempotency-Key') !== null);
    }

    public function test_every_operation_is_listed_once(): void
    {
        $keys = array_map(fn ($case) => "{$case[0]} {$case[1]}", RouteManifest::cases());

        $this->assertSame($keys, array_values(array_unique($keys)));
        $this->assertGreaterThan(100, count($keys));
    }

    public function test_list_methods_return_list_objects(): void
    {
        $http = new FakeTransport(FakeTransport::json(['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/events']));

        $this->assertInstanceOf(ListObject::class, (new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]))->events->all());
    }
}
