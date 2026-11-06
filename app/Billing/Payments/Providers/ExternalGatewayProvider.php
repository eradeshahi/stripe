<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\PaymentResult;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Talks to an outside payment service over a small HTTP contract:
 *
 *   POST {endpoint}/payments  -> {"reference": "...", "redirect_url": "...", "status": "requires_action"}
 *   POST {endpoint}/charges   -> {"reference": "...", "status": "succeeded|failed|pending", "failure_code": "...", "failure_message": "..."}
 *                                off-session charge of a payment method token (provider "external"); a pending charge is settled by callback.
 *   callback to /webhooks/payments/external, see SignedCallbackProvider and CallbackGuard.
 *
 * For a specific gateway, write a sibling class with the same interface and register it in PaymentManager.
 */
class ExternalGatewayProvider extends SignedCallbackProvider
{
    public function name(): string
    {
        return 'external';
    }

    public function createPayment(Payment $payment, Invoice $invoice, array $options = []): PaymentResult
    {
        if (blank($this->config['endpoint'] ?? null)) {
            return PaymentResult::failed('provider_not_configured', 'The payment service endpoint is not configured.');
        }

        try {
            $response = Http::baseUrl((string) $this->config['endpoint'])
                ->withToken((string) ($this->config['token'] ?? ''))
                ->withHeaders(['Idempotency-Key' => $payment->id])
                ->timeout($this->config['timeout'] ?? 10)
                ->acceptJson()
                ->post('/payments', [
                    'payment_id' => $payment->id,
                    'livemode' => (bool) ($this->config['livemode'] ?? $payment->livemode),
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->number,
                    'customer_id' => $invoice->customer_id,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'description' => "Invoice {$invoice->number}",
                    'return_url' => $options['return_url'] ?? null,
                    'callback_url' => route('webhooks.payments', ['provider' => $this->name()]),
                ]);
        } catch (ConnectionException $e) {
            // The cURL message names the operator's endpoint: log it, never hand it to the tenant.
            report($e);

            return PaymentResult::failed('provider_unavailable', 'The payment service could not be reached.');
        }

        if ($response->failed()) {
            return PaymentResult::failed('provider_error', "Payment service responded with HTTP {$response->status()}.");
        }

        $redirect = $response->json('redirect_url');
        $schemes = app()->isProduction() ? ['https'] : ['https', 'http'];

        if ($redirect !== null && ! in_array(strtolower((string) parse_url((string) $redirect, PHP_URL_SCHEME)), $schemes, true)) {
            return PaymentResult::failed('provider_error', 'Payment service returned an unsafe redirect URL.');
        }

        return new PaymentResult(
            status: PaymentStatus::tryFrom((string) $response->json('status')) ?? PaymentStatus::RequiresAction,
            reference: $response->json('reference'),
            redirectUrl: $redirect,
        );
    }

    /** Only methods holding a token of this gateway can be charged without the customer. */
    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return $method?->provider === $this->name() && filled($this->config['endpoint'] ?? null);
    }

    public function chargeOffSession(Payment $payment, Invoice $invoice, ?PaymentMethod $method = null): PaymentResult
    {
        if (! $this->canChargeOffSession($method)) {
            return PaymentResult::failed(
                'off_session_not_supported',
                'The external gateway needs an attached payment method with an external token to charge without the customer; otherwise use collection_method=send_invoice.',
            );
        }

        try {
            $response = Http::baseUrl((string) $this->config['endpoint'])
                ->withToken((string) ($this->config['token'] ?? ''))
                ->withHeaders(['Idempotency-Key' => $payment->id])
                ->timeout($this->config['timeout'] ?? 10)
                ->acceptJson()
                ->post('/charges', [
                    'payment_id' => $payment->id,
                    'livemode' => (bool) ($this->config['livemode'] ?? $payment->livemode),
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->number,
                    'customer_id' => $invoice->customer_id,
                    'payment_method_id' => $method->id,
                    'payment_method_type' => $method->type,
                    'payment_method' => $method->provider_reference,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'description' => "Invoice {$invoice->number}",
                    'callback_url' => route('webhooks.payments', ['provider' => $this->name()]),
                ]);
        } catch (ConnectionException $e) {
            report($e);

            return PaymentResult::failed('provider_unavailable', 'The payment service could not be reached.');
        }

        $status = PaymentStatus::tryFrom((string) $response->json('status'));

        // A declined charge may come with a 4xx; any other non-2xx answer is a gateway problem, not a decline.
        if ($response->failed() && $status !== PaymentStatus::Failed) {
            return PaymentResult::failed('provider_error', "Payment service responded with HTTP {$response->status()}.");
        }

        if (! in_array($status, [PaymentStatus::Succeeded, PaymentStatus::Failed, PaymentStatus::Pending], true)) {
            return PaymentResult::failed('provider_error', 'Payment service returned an unknown charge status.');
        }

        return new PaymentResult(
            status: $status,
            reference: $response->json('reference'),
            failureCode: $status === PaymentStatus::Failed ? ($response->json('failure_code') ?: 'payment_failed') : null,
            failureMessage: $status === PaymentStatus::Failed ? $response->json('failure_message') : null,
        );
    }
}
