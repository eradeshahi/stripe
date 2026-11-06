<?php

namespace Tests\Feature\Sdk;

use BillingPlatform\Sdk\Tests\Support\RouteManifest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The SDK wraps exactly the API's /v1 routes: a new route without an SDK method (or the reverse) fails here. */
class SdkRouteParityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__.'/../../../sdk/php/autoload.php';
        require_once __DIR__.'/../../../sdk/php/tests/Support/RouteManifest.php';
    }

    /** @return array<string, true> */
    private function actualRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'v1/')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $routes["{$method} /{$route->uri()}"] = true;
                }
            }
        }

        return $routes;
    }

    public function test_every_sdk_operation_hits_a_real_route_and_every_route_has_an_sdk_operation(): void
    {
        $covered = [];

        foreach (RouteManifest::cases() as [$method, $path]) {
            $route = Route::getRoutes()->match(Request::create($path, $method));
            $this->assertInstanceOf(LaravelRoute::class, $route);
            $covered["{$method} /{$route->uri()}"] = true;
        }

        $actual = $this->actualRoutes();

        $this->assertSame([], array_keys(array_diff_key($actual, $covered)), 'API routes without an SDK method');
        $this->assertSame([], array_keys(array_diff_key($covered, $actual)), 'SDK methods without an API route');
    }
}
