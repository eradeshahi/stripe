<?php

namespace App\Http\Middleware;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Per API key, one-second window; live and test keys are limited independently. */
class RateLimitApiKey
{
    public function __construct(private readonly BillingContext $context, private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'billing:rate:'.($this->context->apiKey()?->getKey() ?? $request->ip());
        $max = $this->context->livemode()
            ? (int) config('billing.rate_limit.live_per_second')
            : (int) config('billing.rate_limit.test_per_second');

        if ($this->limiter->tooManyAttempts($key, $max)) {
            throw BillingException::rateLimited(max(1, $this->limiter->availableIn($key)));
        }

        $this->limiter->hit($key, 1);

        return $next($request);
    }
}
