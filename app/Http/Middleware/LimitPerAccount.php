<?php

namespace App\Http\Middleware;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A per-minute cap for expensive routes (report runs, PDFs, outbound test deliveries), counted per account and mode
 * so creating more API keys does not raise it. Usage: billing.limit:{name},{per minute}.
 */
class LimitPerAccount
{
    public function __construct(private readonly BillingContext $context, private readonly RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next, string $name, string $perMinute): Response
    {
        $key = "billing:limit:{$name}:".$this->context->accountId().':'.($this->context->livemode() ? 'live' : 'test');

        if ($this->limiter->tooManyAttempts($key, (int) $perMinute)) {
            throw BillingException::rateLimited(max(1, $this->limiter->availableIn($key)));
        }

        $this->limiter->hit($key, 60);

        return $next($request);
    }
}
