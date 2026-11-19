<?php

use App\Billing\Exceptions\ApiExceptionRenderer;
use App\Billing\Exceptions\BillingException;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnforceKeyScope;
use App\Http\Middleware\Idempotency;
use App\Http\Middleware\LimitPerAccount;
use App\Http\Middleware\RateLimitApiKey;
use App\Http\Middleware\RejectMalformedInput;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'v1',
        then: function (): void {
            Route::middleware('api')->prefix('webhooks')->group(base_path('routes/webhooks.php'));
            Route::middleware('web')->group(base_path('routes/hosted.php'));
            Route::group([], base_path('routes/payments.php'));
            Route::group([], base_path('routes/branding.php'));
            // No session, no auth: aggregate counts only.
            Route::get('health', HealthController::class)->middleware('throttle:120,1');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->api(prepend: [RejectMalformedInput::class]);

        $middleware->alias([
            'billing.auth' => AuthenticateApiKey::class,
            'billing.ratelimit' => RateLimitApiKey::class,
            'billing.idempotency' => Idempotency::class,
            'billing.scope' => EnforceKeyScope::class,
            'billing.limit' => LimitPerAccount::class,
        ]);

        // The tenant context must exist before route-model binding resolves any model.
        foreach ([AuthenticateApiKey::class, RateLimitApiKey::class, EnforceKeyScope::class, Idempotency::class] as $class) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $class);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('v1', 'v1/*', 'webhooks/*') || $request->expectsJson(),
        );
        $exceptions->dontReport(BillingException::class);
        $exceptions->render((new ApiExceptionRenderer)(...));
    })->create();
