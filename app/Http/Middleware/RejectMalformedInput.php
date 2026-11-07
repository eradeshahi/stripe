<?php

namespace App\Http\Middleware;

use App\Billing\Exceptions\BillingException;
use Closure;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects a /v1 request whose JSON body does not parse or whose input is not valid UTF-8 (or holds a NUL byte,
 * which Postgres cannot store), instead of dropping it.
 */
class RejectMalformedInput
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('v1/*')) {
            return $next($request);
        }

        $body = (string) $request->getContent();

        if ($request->isJson() && trim($body) !== '') {
            try {
                $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw BillingException::invalid('Invalid JSON received in the request body.');
            }

            if (! is_array($decoded)) {
                throw BillingException::invalid('The JSON request body must be an object.');
            }

            if (! $this->isUtf8($decoded)) {
                throw BillingException::invalid('Parameters must be valid UTF-8 strings without NUL bytes.');
            }
        }

        foreach (['Authorization', 'Idempotency-Key'] as $header) {
            if (! mb_check_encoding((string) $request->headers->get($header), 'UTF-8')) {
                throw BillingException::invalid('The :header header is not valid UTF-8.', replace: ['header' => $header]);
            }
        }

        foreach ([$request->query->all(), $request->isJson() ? [] : $request->request->all()] as $input) {
            foreach ($input as $key => $value) {
                if (! $this->isUtf8([$key => $value])) {
                    $param = mb_check_encoding((string) $key, 'UTF-8') ? (string) $key : null;

                    throw BillingException::invalid('Parameters must be valid UTF-8 strings without NUL bytes.', $param);
                }
            }
        }

        return $next($request);
    }

    /** @param  array<mixed>  $input */
    private function isUtf8(array $input): bool
    {
        foreach ($input as $key => $value) {
            if (! mb_check_encoding((string) $key, 'UTF-8') || str_contains((string) $key, "\0")
                || (is_string($value) && (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")))
                || (is_array($value) && ! $this->isUtf8($value))) {
                return false;
            }
        }

        return true;
    }
}
