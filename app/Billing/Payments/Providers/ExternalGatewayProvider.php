<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\PaymentProvider;
use App\Billing\Payments\PaymentResult;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Talks to an outside payment service over a small HTTP contract:
 *
 *   POST {endpoint}/payments  -> {"reference": "...", "redirect_url": "...", "status": "requires_action"}
 *   callback to /webhooks/payments/external, signed with X-Signature = hex(hmac_sha256(body, secret)):
 *     {"payment_id": "pay_...", "reference": "...", "status": "succeeded|failed", "failure_code": "...", "failure_message": "..."}
 *
 * For a specific gateway, write a sibling class with the same interface and register it in PaymentManager.
 */
class ExternalGatewayProvider implements PaymentProvider
{
    /**
     * @param  array{endpoint: ?string, token: ?string, webhook_secret: ?string, timeout: int}  $config
     */
    public function __construct(private readonly array $config) {}

    public function name(): string
    {
        return 'external';
    }

    public function createPayment(Payment $payment, Invoice $invoice, array $options = []): PaymentResult
    {
        try {
            $response = Http::baseUrl((string) $this->config['endpoint'])
                ->withToken((string) $this->config['token'])
                ->timeout($this->config['timeout'])
                ->acceptJson()
                ->post('/payments', [
                    'payment_id' => $payment->id,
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
            return PaymentResult::failed('provider_unavailable', $e->getMessage());
        }

        if ($response->failed()) {
            return PaymentResult::failed('provider_error', "Payment service responded with HTTP {$response->status()}.");
        }

        return new PaymentResult(
            status: PaymentStatus::tryFrom((string) $response->json('status')) ?? PaymentStatus::RequiresAction,
            reference: $response->json('reference'),
            redirectUrl: $response->json('redirect_url'),
        );
    }

    public function chargeOffSession(Payment $payment, Invoice $invoice): PaymentResult
    {
        return PaymentResult::failed(
            'off_session_not_supported',
            'The external gateway cannot charge without the customer; use collection_method=send_invoice.',
        );
    }

    public function parseWebhook(Request $request): PaymentResult
    {
        $expected = hash_hmac('sha256', $request->getContent(), (string) $this->config['webhook_secret']);

        if (! $this->config['webhook_secret'] || ! hash_equals($expected, (string) $request->header('X-Signature'))) {
            throw new BillingException('Invalid webhook signature.', 'authentication_error', status: 401);
        }

        $status = PaymentStatus::tryFrom((string) $request->json('status'));

        if (! in_array($status, [PaymentStatus::Succeeded, PaymentStatus::Failed, PaymentStatus::Canceled], true)) {
            throw BillingException::invalid('Unknown payment status.', 'status');
        }

        return new PaymentResult(
            status: $status,
            reference: $request->json('reference'),
            failureCode: $request->json('failure_code'),
            failureMessage: $request->json('failure_message'),
            paymentId: $request->json('payment_id'),
        );
    }
}
