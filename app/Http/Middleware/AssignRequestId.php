<?php

namespace App\Http\Middleware;

use App\Models\RequestLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Stamps Request-Id on every API response and writes the request log once the response has been sent.
 * Global, so 404/405/413 errors raised before routing are covered too.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('v1', 'v1/*', 'webhooks/*')) {
            return $next($request);
        }

        $id = 'req_'.strtolower((string) Str::ulid());
        $request->attributes->set('billing.request_id', $id);
        $request->attributes->set('billing.started_at', hrtime(true));

        $response = $next($request);
        $response->headers->set('Request-Id', $id);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $id = $request->attributes->get('billing.request_id');

        if (! $id || $request->attributes->get('billing.skip_log')) {
            return;
        }

        try {
            RequestLog::create([
                'id' => $id,
                'account_id' => $request->attributes->get('billing.account_id'),
                'livemode' => (bool) $request->attributes->get('billing.livemode', false),
                'api_key_prefix' => $request->attributes->get('billing.key_prefix'),
                'method' => $request->method(),
                'path' => '/'.$request->path(),
                'status' => $response->getStatusCode(),
                'duration_ms' => (int) ((hrtime(true) - $request->attributes->get('billing.started_at', hrtime(true))) / 1e6),
                'idempotency_key' => Str::limit((string) $request->header('Idempotency-Key'), 255, '') ?: null,
                'error_type' => $this->errorType($response),
                'ip' => $request->ip(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function errorType(Response $response): ?string
    {
        if ($response->getStatusCode() < 400) {
            return null;
        }

        $body = json_decode((string) $response->getContent(), true);

        return is_array($body) ? ($body['error']['type'] ?? null) : null;
    }
}
