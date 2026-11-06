<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\PaymentResult;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;

/** Base for drivers: holds the connection and refuses every capability the driver does not override. */
abstract class AbstractGatewayDriver implements GatewayDriver
{
    public function __construct(protected readonly GatewayConnection $connection) {}

    public function connection(): GatewayConnection
    {
        return $this->connection;
    }

    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        throw GatewayException::unsupported(GatewayCapability::ReturnVerify);
    }

    public function verifyWebhook(Request $request): ?PaymentResult
    {
        throw GatewayException::unsupported(GatewayCapability::Webhook);
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return false;
    }

    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        return PaymentResult::failed('off_session_not_supported', 'This payment gateway cannot charge without the customer.');
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): RefundResult
    {
        throw GatewayException::unsupported(GatewayCapability::Refunds);
    }
}
