<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Exceptions\BillingException;

final class GatewayException extends BillingException
{
    /** No gateway can collect: a normal state, reported as a clear 400. */
    public static function unavailable(string $message = 'No payment gateway can collect this payment. Report it with POST /v1/invoices/{id}/pay instead.', ?string $param = null): self
    {
        return new self($message, param: $param, errorCode: 'payment_gateway_unavailable');
    }

    /** Thrown by verifyWebhook() when the signature or source is not trusted. */
    public static function invalidSignature(string $message = 'Missing or invalid webhook signature.'): self
    {
        return new self($message, 'authentication_error', status: 401, errorCode: 'invalid_signature');
    }

    /** The gateway refused to create the webhook endpoint; $message is safe to show (no credentials). */
    public static function registrationFailed(string $message): self
    {
        return new self($message, errorCode: 'webhook_registration_failed');
    }

    public static function unsupported(GatewayCapability $capability): self
    {
        return new self("This payment gateway does not support {$capability->value}.", errorCode: 'payment_gateway_unsupported');
    }
}
