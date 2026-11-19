<?php

namespace App\Http\Middleware;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Idempotency-Key on POST/DELETE, scoped to the key's account + mode. Only successful (2xx) results are
 * stored; a request that failed is simply retried with the same key.
 */
class Idempotency
{
    public const RETENTION_HOURS = 24;

    /** A key still marked in-flight after this long belongs to a crashed request and may be reused. */
    public const ABANDONED_AFTER_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null || ! in_array($request->method(), ['POST', 'DELETE'], true)) {
            return $next($request);
        }

        if ($key === '' || strlen($key) > 255) {
            throw BillingException::idempotency('Idempotency keys must be between 1 and 255 characters.', code: 'idempotency_key_invalid');
        }

        $hash = $this->fingerprint($request);
        $record = IdempotencyKey::query()->where('key', $key)->first();

        if ($record && ($record->created_at->lt(now()->subHours(self::RETENTION_HOURS))
            || ($record->response_status === null && $record->created_at->lt(now()->subSeconds(self::ABANDONED_AFTER_SECONDS))))) {
            $record->delete();
            $record = null;
        }

        if ($record) {
            return $this->replay($record, $hash);
        }

        try {
            // Own (sub)transaction: on Postgres a unique violation poisons the surrounding transaction, if any.
            $record = DB::transaction(fn () => IdempotencyKey::create([
                'key' => $key,
                'request_hash' => $hash,
                'method' => $request->method(),
                'path' => '/'.$request->path(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->replay(IdempotencyKey::query()->where('key', $key)->firstOrFail(), $hash);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $record->delete();

            throw $e;
        }

        if ($response->isSuccessful()) {
            $record->update(['response_status' => $response->getStatusCode(), 'response_body' => $response->getContent()]);
        } else {
            $record->delete();
        }

        return $response;
    }

    private function replay(IdempotencyKey $record, string $hash): Response
    {
        if (! hash_equals($record->request_hash, $hash)) {
            throw BillingException::idempotency(
                'Keys for idempotent requests can only be used with the same parameters they were first used with.'
            );
        }

        if ($record->response_status === null) {
            throw BillingException::idempotency(
                'A request with this idempotency key is still being processed.',
                409,
                'idempotency_key_in_use',
            );
        }

        return response($record->response_body, $record->response_status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }

    private function fingerprint(Request $request): string
    {
        $params = $request->all();
        $this->sortKeys($params);

        // A restricted key only replays its own requests: a replay skips the controller, and with it the check that
        // the key may read what the first caller expanded.
        $key = app(BillingContext::class)->apiKey();
        $owner = $key?->isRestricted() ? ' restricted:'.$key->getKey() : '';

        return hash('sha256', $request->method().' /'.$request->path().' '.json_encode($params).$owner);
    }

    private function sortKeys(array &$value): void
    {
        ksort($value);

        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortKeys($item);
            }
        }
    }
}
