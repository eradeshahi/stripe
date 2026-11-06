<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\PaymentResult;
use App\Models\PaymentMethod;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Platform provider talking to an operator-configured payment service (env BILLING_EXTERNAL_PAYMENT_*):
 *
 *   POST {endpoint}/payments  -> {"reference": "...", "redirect_url": "...", "status": "requires_action"}
 *   POST {endpoint}/charges   -> {"reference": "...", "status": "succeeded|failed|pending", "failure_code": "...", "failure_message": "..."}
 *                                off-session charge of a payment method token (provider "external"); a pending charge is settled by callback.
 *   callback to /webhooks/payments/external, see SignedCallbackProvider and CallbackGuard.
 *
 * Its endpoint comes from the operator's env, never from a merchant: merchant gateways are GatewayDriver connections.
 */
class ExternalGatewayProvider extends SignedCallbackProvider
{
    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition('external', 'External payment service', capabilities: [GatewayCapability::Redirect, GatewayCapability::Webhook, GatewayCapability::OffSession]);
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if (! $this->configured()) {
            return PaymentResult::failed('provider_not_configured', 'The payment service endpoint is not configured.');
        }

        try {
            $response = $this->http($request)->post('/payments', $this->body($request) + ['return_url' => $request->returnUrl]);
        } catch (ConnectionException $e) {
            // The cURL message names the operator's endpoint: log it, never hand it to the tenant.
            report($e);

            return PaymentResult::failed('provider_unavailable', 'The payment service could not be reached.');
        }

        if ($response->failed()) {
            return PaymentResult::failed('provider_error', "Payment service responded with HTTP {$response->status()}.");
        }

        $redirect = $response->json('redirect_url');

        return new PaymentResult(
            status: PaymentStatus::tryFrom((string) $response->json('status')) ?? PaymentStatus::RequiresAction,
            reference: $response->json('reference'),
            redirect: is_string($redirect) ? PaymentRedirect::get($redirect) : null,
        );
    }

    /** Only methods holding a token of this gateway can be charged without the customer. */
    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return $method?->provider === 'external' && $method->payment_gateway_id === null && $this->configured();
    }

    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        if (! $this->canChargeOffSession($method)) {
            return PaymentResult::failed(
                'off_session_not_supported',
                'The external gateway needs an attached payment method with an external token to charge without the customer; otherwise use collection_method=send_invoice.',
            );
        }

        try {
            $response = $this->http($request)->post('/charges', $this->body($request) + [
                'payment_method_id' => $method->id,
                'payment_method_type' => $method->type,
                'payment_method' => $method->provider_reference,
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

    public function configured(): bool
    {
        return filled($this->connection->credential('endpoint'));
    }

    private function http(PaymentRequest $request): PendingRequest
    {
        return Http::baseUrl((string) $this->connection->credential('endpoint'))
            ->withToken((string) $this->connection->credential('token'))
            ->withHeaders(['Idempotency-Key' => $request->idempotencyKey()])
            ->timeout((int) ($this->connection->credential('timeout') ?? 10))
            ->acceptJson();
    }

    /** @return array<string, mixed> */
    private function body(PaymentRequest $request): array
    {
        return [
            'payment_id' => $request->payment->id,
            'livemode' => $this->connection->livemode,
            'invoice_id' => $request->invoice->id,
            'invoice_number' => $request->invoice->number,
            'customer_id' => $request->invoice->customer_id,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'description' => "Invoice {$request->invoice->number}",
            'callback_url' => $this->connection->webhookUrl(),
        ];
    }
}
