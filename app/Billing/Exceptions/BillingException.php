<?php

namespace App\Billing\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A request the billing domain refuses, rendered in Stripe's error shape.
 */
class BillingException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $type = 'invalid_request_error',
        public readonly ?string $param = null,
        public readonly int $status = 400,
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $message, ?string $param = null): self
    {
        return new self($message, param: $param);
    }

    public static function state(string $message): self
    {
        return new self($message, status: 409);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => array_filter([
                'type' => $this->type,
                'message' => $this->getMessage(),
                'param' => $this->param,
            ]),
        ], $this->status);
    }
}
