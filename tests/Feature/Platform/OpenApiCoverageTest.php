<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class OpenApiCoverageTest extends TestCase
{
    public function test_openapi_spec_documents_exactly_the_v1_routes(): void
    {
        $documented = [];
        $path = null;
        foreach (file(base_path('docs/openapi.yaml'), FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match("~^  '?(/v1/[^\\s']+)'?:$~", $line, $m)) {
                $path = $m[1];
            } elseif ($path && preg_match('~^    (get|post|delete|put|patch):$~', $line, $m)) {
                $documented[] = strtoupper($m[1]).' '.preg_replace('~\{[^}]+\}~', '{}', $path);
            } elseif (preg_match('~^\S~', $line)) {
                $path = null;
            }
        }

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'v1/'))
            ->flatMap(fn ($route) => collect($route->methods())->reject(fn ($m) => $m === 'HEAD')
                ->map(fn ($m) => $m.' /'.preg_replace('~\{[^}]+\}~', '{}', $route->uri())));

        $this->assertEqualsCanonicalizing($routes->values()->all(), $documented);
    }

    public function test_openapi_spec_is_regenerated_from_the_code(): void
    {
        $this->artisan('docs:openapi --check')->assertExitCode(0);
    }
}
