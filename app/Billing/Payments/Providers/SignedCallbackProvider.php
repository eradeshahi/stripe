<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\CallbackGuard;
use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\PaymentResult;
use Illuminate\Http\Request;

/**
 * The env-configured platform providers (/webhooks/payments/{provider}). Shared callback contract (JSON body,
 * X-Timestamp + X-Signature checked by CallbackGuard):
 *   {"callback_id": "...", "payment_id": "pay_...", "reference": "...", "status": "succeeded|failed|canceled|requires_action",
 *    "amount": 1000, "currency": "usd", "failure_code": "...", "failure_message": "...",
 *    "payment_method_details": {"type": "card|external", "token": "...", "card": {"brand", "last4", "exp_month", "exp_year"}, "billing_details": {}}}
 * payment_method_details is optional and only read on "succeeded": the reusable token is attached to the paying customer.
 */
abstract class SignedCallbackProvider extends AbstractGatewayDriver
{
    /** @return list<string> */
    public function callbackSecrets(): array
    {
        $raw = implode(',', (array) ($this->connection->credentials()['webhook_secret'] ?? []));

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /** @return list<string> */
    public function allowedIps(): array
    {
        return array_values(array_filter((array) ($this->connection->credentials()['allowed_ips'] ?? [])));
    }

    public function verifyWebhook(Request $request): PaymentResult
    {
        (new CallbackGuard((int) config('billing.payments.callback_tolerance_seconds', 300)))
            ->assertTrusted($request, $this->callbackSecrets(), $this->allowedIps());

        $body = json_decode($request->getContent(), true);
        $status = is_array($body) ? PaymentStatus::tryFrom((string) ($body['status'] ?? '')) : null;

        if (! in_array($status, [PaymentStatus::Succeeded, PaymentStatus::Failed, PaymentStatus::Canceled, PaymentStatus::RequiresAction], true)) {
            throw BillingException::invalid('Unknown payment status.', 'status');
        }

        $text = fn (string $key): ?string => isset($body[$key]) && is_string($body[$key]) && $body[$key] !== '' ? $body[$key] : null;

        if ($text('payment_id') === null && $text('reference') === null) {
            throw BillingException::invalid('A callback needs a payment_id or reference.', 'payment_id');
        }

        if (isset($body['amount']) && ! is_int($body['amount'])) {
            throw BillingException::invalid('The amount must be an integer in the smallest currency unit.', 'amount');
        }

        return new PaymentResult(
            status: $status,
            reference: $text('reference'),
            failureCode: $text('failure_code'),
            failureMessage: $text('failure_message'),
            paymentId: $text('payment_id'),
            callbackId: $text('callback_id'),
            amount: $body['amount'] ?? null,
            currency: $text('currency'),
            paymentMethod: $status === PaymentStatus::Succeeded && is_array($body['payment_method_details'] ?? null) ? $body['payment_method_details'] : null,
        );
    }
}
