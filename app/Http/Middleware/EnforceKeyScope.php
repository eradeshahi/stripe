<?php

namespace App\Http\Middleware;

use App\Billing\Support\BillingContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware: `billing.scope:customers,write`. Secret keys always pass. */
class EnforceKeyScope
{
    public function __construct(private readonly BillingContext $context) {}

    public function handle(Request $request, Closure $next, string $resource, string $level = 'read'): Response
    {
        $this->context->authorize($resource, $level);

        return $next($request);
    }
}
