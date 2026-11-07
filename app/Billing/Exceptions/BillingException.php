<?php

namespace App\Billing\Exceptions;

use App\Billing\Support\Locale;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A request the billing domain refuses, rendered in Stripe's error shape.
 */
class BillingException extends RuntimeException
{
    /**
     * $message may hold `:name` placeholders filled from $replace; the API message is the filled text, the dashboard
     * translates the template (lang/fa.json) and fills the same values.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, scalar|null>  $replace
     */
    public function __construct(
        string $message,
        public readonly string $type = 'invalid_request_error',
        public readonly ?string $param = null,
        public readonly int $status = 400,
        public readonly ?string $errorCode = null,
        public readonly array $headers = [],
        public readonly array $replace = [],
    ) {
        $this->template = $message;
        parent::__construct($replace === [] ? $message : self::fill($message, $replace));
    }

    public readonly string $template;

    /** Replacement names holding a state word (open, void, ...) that the Persian dashboard shows translated. */
    private const STATE_WORDS = ['status', 'state', 'verb'];

    /** @param  array<string, scalar|null>  $replace */
    private static function fill(string $template, array $replace): string
    {
        return strtr($template, array_combine(
            array_map(fn ($key) => ':'.$key, array_keys($replace)),
            array_map(fn ($value) => (string) $value, array_values($replace)),
        ));
    }

    public static function invalid(string $message, ?string $param = null, array $replace = []): self
    {
        return new self($message, param: $param, errorCode: 'parameter_invalid', replace: $replace);
    }

    public static function state(string $message, array $replace = []): self
    {
        return new self($message, status: 409, errorCode: 'state_conflict', replace: $replace);
    }

    public static function missing(string $message, ?string $param = null, array $replace = []): self
    {
        return new self($message, param: $param, status: 404, errorCode: 'resource_missing', replace: $replace);
    }

    /** An id sent in the body or query that does not resolve (unknown, other account or other mode): 400, like Stripe. */
    public static function noSuch(string $message, ?string $param = null, array $replace = []): self
    {
        return new self($message, param: $param, errorCode: 'resource_missing', replace: $replace);
    }

    public static function unauthenticated(string $message, string $code = 'api_key_invalid', array $replace = []): self
    {
        return new self($message, status: 401, errorCode: $code, headers: ['WWW-Authenticate' => 'Bearer'], replace: $replace);
    }

    public static function forbidden(string $message, array $replace = []): self
    {
        return new self($message, status: 403, errorCode: 'api_key_permission_denied', replace: $replace);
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
        $values = [];

        foreach ($this->replace as $name => $value) {
            $values[$name] = in_array($name, self::STATE_WORDS, true) ? Locale::value($value) : (string) $value;
        }

        $translated = __($this->template, $values);

        return is_string($translated) ? $translated : $this->getMessage();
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
