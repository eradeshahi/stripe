<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\PaymentResult;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Talks to an outside payment service over a small HTTP contract:
 *
 *   POST {endpoint}/payments  -> {"reference": "...", "redirect_url": "...", "status": "requires_action"}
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

    public function chargeOffSession(Payment $payment, Invoice $invoice): PaymentResult
    {
        return PaymentResult::failed(
            'off_session_not_supported',
            'The external gateway cannot charge without the customer; use collection_method=send_invoice.',
        );
    }
}
