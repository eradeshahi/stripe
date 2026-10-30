<?php

namespace App\Http\Middleware;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireTestMode
{
    public function __construct(private readonly BillingContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->livemode()) {
            throw new BillingException('Test clocks are only available in test mode.', errorCode: 'test_clock_livemode_not_allowed');
        }

        return $next($request);
    }
}
