<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\PaymentProvider;
use App\Billing\Payments\PaymentResult;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;

/**
 * Shared callback contract (JSON body, signature checked by CallbackGuard):
 *   {"callback_id": "...", "payment_id": "pay_...", "reference": "...", "status": "succeeded|failed|canceled|requires_action",
 *    "amount": 1000, "currency": "usd", "failure_code": "...", "failure_message": "...",
 *    "payment_method_details": {"type": "card|external", "token": "...", "card": {"brand", "last4", "exp_month", "exp_year"}, "billing_details": {}}}
 * payment_method_details is optional and only read on "succeeded": the reusable token is attached to the paying customer.
 */
abstract class SignedCallbackProvider implements PaymentProvider
{
    /** @param  array{webhook_secret?: string|array|null, allowed_ips?: array}  $config */
    public function __construct(protected readonly array $config) {}

    public function supportsOffSession(): bool
    {
        return false;
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return $this->supportsOffSession();
    }

    public function callbackSecrets(): array
    {
        $raw = implode(',', (array) ($this->config['webhook_secret'] ?? []));

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public function allowedIps(): array
    {
        return array_values(array_filter((array) ($this->config['allowed_ips'] ?? [])));
    }

    public function parseWebhook(Request $request): PaymentResult
    {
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
