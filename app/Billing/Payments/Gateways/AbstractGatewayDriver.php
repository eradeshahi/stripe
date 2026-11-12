<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\PaymentResult;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Payments\RefundStatus;
use App\Models\CheckoutSession;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Refund;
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

    public function returnDetails(Payment $payment, Request $request): array
    {
        return [];
    }

    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        return null;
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

    public function registerWebhook(string $url, ?string $replaces = null): WebhookRegistration
    {
        throw GatewayException::unsupported(GatewayCapability::WebhookRegistration);
    }

    public function removeWebhook(string $id): void
    {
        throw GatewayException::unsupported(GatewayCapability::WebhookRegistration);
    }

    public function createSetup(SetupRequest $request): PaymentResult
    {
        throw GatewayException::unsupported(GatewayCapability::Setup);
    }

    public function verifySetup(CheckoutSession $session): ?PaymentMethodNotice
    {
        return null;
    }

    public function expireSetup(CheckoutSession $session): void {}

    /**
     * Idempotency key of a gateway refund: a retry of an unrecorded refund (a timeout) repeats it, while a second
     * refund of the same amount gets a new key once the first is recorded, pending or not. A refund that failed gives
     * its amount back, so the failed ones are counted too: the next attempt must not replay the failed one.
     */
    protected function refundKey(Payment $payment, int $amount): string
    {
        $failed = Refund::query()->where('payment_id', $payment->id)->whereIn('status', [RefundStatus::Failed, RefundStatus::Canceled])->count();

        return "refund_{$payment->id}_".app(RefundRecorder::class)->refundable($payment)."_{$amount}".($failed > 0 ? "_{$failed}" : '');
    }
}
