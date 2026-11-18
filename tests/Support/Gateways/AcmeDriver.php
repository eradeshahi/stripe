<?php

namespace Tests\Support\Gateways;

use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\Gateways\CredentialField;
use App\Billing\Payments\Gateways\GatewayAmount;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\Gateways\RefundResult;
use App\Billing\Payments\PaymentResult;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * A made-up gateway exercising every capability, used by the core tests and as the reference for real drivers.
 * Amounts go out as decimal strings; `redirect` = post makes it answer with a POST form like a Shaparak bank.
 */
class AcmeDriver extends AbstractGatewayDriver
{
    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'acme',
            label: 'Acme Pay',
            credentials: [
                new CredentialField('merchant_id', 'Merchant id', secret: false),
                new CredentialField('api_key', 'API key'),
                new CredentialField('webhook_secret', 'Webhook signing secret', required: false),
                new CredentialField('redirect', 'Redirect method (get or post)', secret: false, required: false),
            ],
            currencies: ['usd', 'irr'],
            minimumAmounts: ['irr' => 10000],
            capabilities: array_values(array_filter(GatewayCapability::cases(), fn (GatewayCapability $c) => ! in_array($c, [GatewayCapability::WebhookRegistration, GatewayCapability::Setup], true))),
            sandbox: true,
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $response = $this->http()->withHeaders(['Idempotency-Key' => $request->idempotencyKey()])->post('/v1/payments', [
            'merchant_id' => $this->connection->credential('merchant_id'),
            'amount' => GatewayAmount::toDecimal($request->amount, $request->currency),
            'currency' => strtoupper($request->currency),
            'order_id' => $request->payment->id,
            'callback_url' => $request->returnUrl,
            'redirect' => $this->connection->credential('redirect') ?? 'get',
        ]);

        if ($response->failed() || ! is_string($response->json('id'))) {
            return PaymentResult::failed('gateway_error', 'Acme refused the payment.');
        }

        $redirect = $response->json('form')
            ? PaymentRedirect::post((string) $response->json('url'), (array) $response->json('form'))
            : PaymentRedirect::get((string) $response->json('url'));

        return PaymentResult::requiresAction($redirect, $response->json('id'));
    }

    /** The browser only says which payment came back; Acme's verify call decides the outcome. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        if ($request->input('ref') !== $payment->provider_reference) {
            return PaymentResult::failed('reference_mismatch', 'The gateway returned another payment.');
        }

        return $this->map($this->http()->post("/v1/payments/{$payment->provider_reference}/verify")->json() ?? [], $payment->currency);
    }

    /** Reconciliation: Acme's status endpoint; anything but paid or failed decides nothing. */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        $body = $this->http()->get("/v1/payments/{$payment->provider_reference}")->throw()->json() ?? [];

        return in_array($body['status'] ?? null, ['paid', 'failed'], true) ? $this->map($body, $payment->currency) : null;
    }

    public function verifyWebhook(Request $request): ?PaymentResult
    {
        $secret = $this->connection->credential('webhook_secret');
        $signature = (string) $request->header('Acme-Signature');

        if ($secret === null || ! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            throw GatewayException::invalidSignature();
        }

        $event = json_decode($request->getContent(), true);

        if (! is_array($event) || ($event['type'] ?? null) !== 'payment.updated' || ! is_array($event['payment'] ?? null)) {
            return null;
        }

        $result = $this->map($event['payment'], null);

        return new PaymentResult($result->status, $result->reference, failureCode: $result->failureCode, failureMessage: $result->failureMessage,
            callbackId: (string) ($event['id'] ?? ''), amount: $result->amount, currency: $result->currency, paymentMethod: $result->paymentMethod);
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return str_starts_with((string) $method?->provider_reference, 'acme_tok_');
    }

    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        return $this->map($this->http()->withHeaders(['Idempotency-Key' => $request->idempotencyKey()])->post('/v1/charges', [
            'token' => $method?->provider_reference,
            'amount' => GatewayAmount::toDecimal($request->amount, $request->currency),
            'currency' => strtoupper($request->currency),
            'order_id' => $request->payment->id,
        ])->json() ?? [], $request->currency);
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): RefundResult
    {
        $response = $this->http()->post("/v1/payments/{$payment->provider_reference}/refunds", ['amount' => GatewayAmount::toDecimal($amount, $payment->collectedCurrency())]);

        return $response->json('status') === 'refunded'
            ? RefundResult::succeeded((string) $response->json('id'))
            : RefundResult::failed('refund_declined', (string) ($response->json('message') ?? 'Declined'));
    }

    /** @param  array<string, mixed>  $body  {id, status: paid|failed|pending, amount: "10.00", currency: "USD", token?} */
    private function map(array $body, ?string $currency): PaymentResult
    {
        $reference = is_string($body['id'] ?? null) ? $body['id'] : null;
        $currency = strtolower((string) ($body['currency'] ?? $currency));

        return match ($body['status'] ?? null) {
            'paid' => PaymentResult::succeeded($reference, GatewayAmount::fromDecimal((string) ($body['amount'] ?? ''), $currency) ?? -1, $currency,
                paymentMethod: isset($body['token']) ? ['type' => 'external', 'token' => $body['token']] : null),
            'pending' => PaymentResult::pending((string) $reference),
            default => PaymentResult::failed((string) ($body['error'] ?? 'declined'), 'Acme declined the payment.', $reference),
        };
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->connection->livemode ? 'https://api.acme-pay.test' : 'https://sandbox.acme-pay.test')
            ->withToken((string) $this->connection->credential('api_key'))
            ->acceptJson()
            ->timeout(10);
    }
}
