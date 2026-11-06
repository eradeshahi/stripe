<?php

namespace App\Billing\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A request the billing domain refuses, rendered in Stripe's error shape.
 */
class BillingException extends RuntimeException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $message,
        public readonly string $type = 'invalid_request_error',
        public readonly ?string $param = null,
        public readonly int $status = 400,
        public readonly ?string $errorCode = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $message, ?string $param = null): self
    {
        return new self($message, param: $param, errorCode: 'parameter_invalid');
    }

    public static function state(string $message): self
    {
        return new self($message, status: 409, errorCode: 'state_conflict');
    }

    public static function missing(string $message, ?string $param = null): self
    {
        return new self($message, param: $param, status: 404, errorCode: 'resource_missing');
    }

    /** An id sent in the body or query that does not resolve (unknown, other account or other mode): 400, like Stripe. */
    public static function noSuch(string $message, ?string $param = null): self
    {
        return new self($message, param: $param, errorCode: 'resource_missing');
    }

    public static function unauthenticated(string $message, string $code = 'api_key_invalid'): self
    {
        return new self($message, status: 401, errorCode: $code, headers: ['WWW-Authenticate' => 'Bearer']);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, status: 403, errorCode: 'api_key_permission_denied');
    }

    public static function idempotency(string $message, int $status = 400, string $code = 'idempotency_key_mismatch'): self
    {
        return new self($message, 'idempotency_error', status: $status, errorCode: $code);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('Too many requests hit the API too quickly.', status: 429, errorCode: 'rate_limit', headers: ['Retry-After' => (string) $retryAfter]);
    }

    /** The message for dashboard notifications: translated when the dashboard runs in Persian (lang/fa.json), else as thrown. The API keeps getMessage(). */
    public function dashboardMessage(): string
    {
        $message = $this->getMessage();
        $translated = __($message);

        return is_string($translated) ? $translated : $message;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => array_filter([
                'type' => $this->type,
                'code' => $this->errorCode,
                'message' => $this->getMessage(),
                'param' => $this->param,
            ], fn ($value) => $value !== null),
        ], $this->status, $this->headers, JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
