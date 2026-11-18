<?php

namespace App\Billing\Payments\Gateways\Drivers;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\GatewayCustomers;
use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\Gateways\CredentialField;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\PaymentMethodNotice;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\Gateways\RefundNotice;
use App\Billing\Payments\Gateways\RefundResult;
use App\Billing\Payments\Gateways\SetupRequest;
use App\Billing\Payments\Gateways\WebhookRegistration;
use App\Billing\Payments\PaymentResult;
use App\Billing\Payments\RefundStatus;
use App\Models\CheckoutSession;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Stripe through Checkout Sessions (customer present) and PaymentIntents (renewals). Test and live are separate
 * connections: the key prefix must match the connection mode and every Stripe object must carry the same livemode.
 * The Stripe amount unit equals ours for every currency this driver offers (zero-decimal ones included).
 */
class StripeDriver extends AbstractGatewayDriver
{
    private const BASE_URL = 'https://api.stripe.com';

    private const API_VERSION = '2024-06-20';

    private const TOLERANCE = 300;

    public const WEBHOOK_EVENTS = [
        'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed',
        'checkout.session.expired', 'payment_intent.succeeded', 'payment_intent.payment_failed',
        'charge.refunded', 'refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated',
        'payment_method.attached', 'payment_method.detached', 'payment_method.updated', 'payment_method.automatically_updated',
        'setup_intent.succeeded', 'customer.deleted',
    ];

    /** Saved-card events mirrored on our customer (plus checkout.session.completed of a mode=setup session). */
    private const METHOD_EVENTS = [
        'payment_method.attached', 'payment_method.detached', 'payment_method.updated', 'payment_method.automatically_updated',
        'setup_intent.succeeded', 'customer.deleted',
    ];

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'stripe',
            label: 'Stripe',
            credentials: [
                new CredentialField('secret_key', 'Secret key (sk_... or restricted rk_...)'),
                new CredentialField('webhook_secret', 'Webhook signing secret (whsec_...)', required: false, help: 'Leave empty: the webhook endpoint is created at Stripe with your key and its secret stored here. Paste a secret only for an endpoint you created yourself.', fromRegistration: true),
            ],
            currencies: [
                'usd', 'eur', 'gbp', 'cad', 'aud', 'nzd', 'chf', 'sek', 'nok', 'dkk', 'pln', 'czk', 'huf', 'ron', 'bgn',
                'aed', 'sgd', 'hkd', 'inr', 'mxn', 'brl', 'thb', 'jpy', 'krw', 'vnd', 'clp',
            ],
            minimumAmounts: [
                'usd' => 50, 'eur' => 50, 'gbp' => 30, 'cad' => 50, 'aud' => 50, 'nzd' => 50, 'chf' => 50, 'sek' => 300, 'nok' => 300,
                'dkk' => 250, 'pln' => 200, 'czk' => 1500, 'huf' => 17500, 'ron' => 250, 'bgn' => 100, 'aed' => 200, 'sgd' => 50,
                'hkd' => 400, 'inr' => 50, 'mxn' => 1000, 'brl' => 50, 'thb' => 1000, 'jpy' => 50,
            ],
            capabilities: [
                GatewayCapability::Redirect, GatewayCapability::ReturnVerify, GatewayCapability::Webhook,
                GatewayCapability::OffSession, GatewayCapability::Refunds, GatewayCapability::RefundWebhooks,
                GatewayCapability::WebhookRegistration, GatewayCapability::Setup,
            ],
            description: 'Cards and wallets through Stripe Checkout; saved cards are charged for renewals.',
            sandbox: true,
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if ($problem = $this->keyProblem()) {
            return PaymentResult::failed('invalid_credentials', $problem);
        }

        $metadata = ['payment_id' => $request->payment->id, 'flow' => 'checkout'];
        $intent = ['metadata' => $metadata, 'description' => $request->description];

        // Only invoices collected automatically ask the customer to save the card for renewals.
        if ($request->invoice->collection_method === CollectionMethod::ChargeAutomatically) {
            $intent['setup_future_usage'] = 'off_session';
        }

        [$response, $customer] = $this->openSession(array_filter([
            'mode' => 'payment',
            'success_url' => $request->returnUrl,
            'cancel_url' => $request->cancelUrl,
            'client_reference_id' => $request->payment->id,
            'metadata' => $metadata,
            'payment_intent_data' => $intent,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $request->currency,
                    'unit_amount' => $request->amount,
                    'product_data' => ['name' => $request->description],
                ],
            ]],
        ], fn ($value) => $value !== null), $request->idempotencyKey(), $request->invoice->customer_id, $request->gatewayCustomer, $request->customerEmail, $request->customerName);

        return $this->opened($response, $customer);
    }

    /** Checkout in mode=setup: the customer saves a card for later; the return and the webhook save it here. */
    public function createSetup(SetupRequest $request): PaymentResult
    {
        if ($problem = $this->keyProblem()) {
            return PaymentResult::failed('invalid_credentials', $problem);
        }

        $metadata = ['checkout_session' => $request->session->id, 'flow' => 'setup'];

        [$response, $customer] = $this->openSession([
            'mode' => 'setup',
            'success_url' => $request->returnUrl,
            'cancel_url' => $request->cancelUrl,
            'payment_method_types' => ['card'],
            'client_reference_id' => $request->session->id,
            'metadata' => $metadata,
            'setup_intent_data' => ['metadata' => $metadata],
            'expires_at' => $request->expiresAt->getTimestamp(),
        ], $request->idempotencyKey(), $request->customerId, $request->gatewayCustomer, $request->customerEmail, $request->customerName);

        return $this->opened($response, $customer);
    }

    public function verifySetup(CheckoutSession $session): ?PaymentMethodNotice
    {
        if ($session->provider_reference === null || $this->keyProblem() !== null) {
            return null;
        }

        $body = $this->fetch("/v1/checkout/sessions/{$session->provider_reference}", ['expand' => ['setup_intent.payment_method']]);

        return ($body['metadata']['checkout_session'] ?? null) === $session->id ? $this->setupSessionNotice($body) : null;
    }

    public function expireSetup(CheckoutSession $session): void
    {
        if ($session->provider_reference === null || $this->keyProblem() !== null) {
            return;
        }

        $response = $this->http()->post("/v1/checkout/sessions/{$session->provider_reference}/expire");

        if ($response->successful() || $response->status() === 404) {
            return;
        }

        $current = $this->fetch("/v1/checkout/sessions/{$session->provider_reference}");

        if (($current['status'] ?? null) === 'expired') {
            return;
        }

        throw ($current['status'] ?? null) === 'complete'
            ? new BillingException('The customer already saved a payment method with this session at Stripe.', status: 409, errorCode: 'checkout_session_not_open')
            : new RuntimeException("Stripe could not expire the setup session (status {$response->status()}).");
    }

    /**
     * A Stripe customer tagged with ours (metadata billing_customer), so cards saved to it later map back.
     *
     * @param  array<string, mixed>  $params
     * @return array{0: Response, 1: ?string} the session answer and the Stripe customer it was opened for
     */
    private function openSession(array $params, string $key, string $customerId, ?string $mapped, ?string $email, ?string $name): array
    {
        // Stripe opens a session for a deleted customer without complaint; a card saved there would be lost to us.
        $customer = $mapped !== null && $this->mappedCustomerGone($mapped) ? null : $mapped;

        for ($attempt = 0; ; $attempt++) {
            if ($customer === null) {
                $created = $this->http()->withHeaders(['Idempotency-Key' => "customer_{$key}".($attempt > 0 ? '_new' : '')])->post('/v1/customers', array_filter([
                    'email' => $email,
                    'name' => $name,
                    'metadata' => ['billing_customer' => $customerId, 'payment_gateway' => (string) $this->connection->id],
                ]));
                $customer = $created->json('id');

                if ($created->failed() || ! is_string($customer) || $created->json('livemode') !== $this->connection->livemode) {
                    return [$created, null];
                }
            }

            $response = $this->http()->withHeaders(['Idempotency-Key' => $key.($attempt > 0 ? '_new' : '')])->post('/v1/checkout/sessions', $params + ['customer' => $customer]);

            if ($attempt > 0 || $mapped === null || $response->json('error.param') !== 'customer') {
                return [$response, $customer];
            }

            $customer = null;
        }
    }

    private function opened(Response $response, ?string $customer): PaymentResult
    {
        $session = $response->json();

        if ($customer === null || $response->failed() || ! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null) || ($session['livemode'] ?? null) !== $this->connection->livemode) {
            return $this->failure($response, 'stripe_error');
        }

        return PaymentResult::requiresAction(PaymentRedirect::get($session['url']), $session['id'], $customer);
    }

    /** The browser only says which payment came back; the Checkout Session and its PaymentIntent decide the outcome. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        return $this->session($payment);
    }

    /** Reconciliation: retrieve the Checkout Session, or the PaymentIntent of an off-session charge still processing. */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        $reference = (string) $payment->provider_reference;

        if ($this->keyProblem() !== null) {
            return null;
        }

        if (str_starts_with($reference, 'cs_')) {
            return $this->session($payment);
        }

        if (! str_starts_with($reference, 'pi_')) {
            return null;
        }

        $intent = $this->object($this->http()->get("/v1/payment_intents/{$reference}", ['expand' => ['payment_method']]));

        if (($intent['metadata']['payment_id'] ?? null) !== $payment->id) {
            return null;
        }

        return match ($intent['status'] ?? null) {
            'succeeded' => $this->collected($intent, $payment, $reference),
            'canceled' => PaymentResult::canceled($reference),
            'requires_payment_method' => PaymentResult::failed(
                (string) ($intent['last_payment_error']['code'] ?? 'payment_failed'),
                $this->clean((string) ($intent['last_payment_error']['message'] ?? 'The payment failed.')),
                $reference,
            ),
            default => null,
        };
    }

    private function session(Payment $payment): PaymentResult
    {
        $reference = (string) $payment->provider_reference;
        $session = $this->object($this->http()->get("/v1/checkout/sessions/{$reference}", ['expand' => ['payment_intent.payment_method']]));

        if (($session['metadata']['payment_id'] ?? null) !== $payment->id) {
            return PaymentResult::pending($reference);
        }

        if (($session['status'] ?? null) === 'expired') {
            return PaymentResult::canceled($reference);
        }

        if (($session['payment_status'] ?? null) === 'paid' && is_array($session['payment_intent'] ?? null)) {
            return $this->collected($session['payment_intent'], $payment, $reference);
        }

        return PaymentResult::pending($reference);
    }

    public function verifyWebhook(Request $request): ?PaymentResult
    {
        $event = $this->authenticate($request);

        if (($event['livemode'] ?? null) !== $this->connection->livemode) {
            return null;
        }

        $object = (array) ($event['data']['object'] ?? []);
        $paymentId = $object['metadata']['payment_id'] ?? null;
        $callbackId = (string) ($event['id'] ?? '');

        if (in_array($event['type'] ?? null, ['charge.refunded', 'refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated'], true)) {
            return $callbackId !== '' ? $this->refundsByWebhook($event['type'], $object, $callbackId) : null;
        }

        if (in_array($event['type'] ?? null, self::METHOD_EVENTS, true) || (($event['type'] ?? null) === 'checkout.session.completed' && ($object['mode'] ?? null) === 'setup')) {
            return $callbackId !== '' ? $this->methodByWebhook($event['type'], (string) ($object['id'] ?? ''), $callbackId) : null;
        }

        if (! is_string($paymentId) || $callbackId === '') {
            return null;
        }

        $collected = fn (mixed $intentId): ?PaymentResult => is_string($intentId) ? $this->collectedByWebhook($intentId, $paymentId, $callbackId) : null;

        return match ($event['type'] ?? null) {
            'checkout.session.completed' => ($object['payment_status'] ?? null) === 'paid' ? $collected($object['payment_intent'] ?? null) : null,
            'checkout.session.async_payment_succeeded' => $collected($object['payment_intent'] ?? null),
            'checkout.session.async_payment_failed' => PaymentResult::failed('payment_failed', 'The payment was not completed.', paymentId: $paymentId, callbackId: $callbackId),
            'checkout.session.expired' => PaymentResult::canceled(paymentId: $paymentId, callbackId: $callbackId),
            'payment_intent.succeeded' => $collected($object['id'] ?? null),
            // A Checkout customer may retry after a decline, so only renewal charges fail on this event.
            'payment_intent.payment_failed' => ($object['metadata']['flow'] ?? null) === 'off_session'
                ? PaymentResult::failed(
                    (string) ($object['last_payment_error']['code'] ?? 'payment_failed'),
                    $this->clean((string) ($object['last_payment_error']['message'] ?? 'The payment failed.')),
                    paymentId: $paymentId, callbackId: $callbackId,
                )
                : null,
            default => null,
        };
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return $method !== null && str_starts_with((string) $method->provider_reference, 'pm_');
    }

    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        if ($problem = $this->keyProblem()) {
            return PaymentResult::failed('invalid_credentials', $problem);
        }

        $token = (string) $method?->provider_reference;
        $saved = $this->http()->get("/v1/payment_methods/{$token}");
        $customer = $saved->json('customer');

        if ($saved->failed() || ! is_string($customer)) {
            return PaymentResult::failed('payment_method_unavailable', 'The saved payment method can no longer be charged.');
        }

        $response = $this->http()->withHeaders(['Idempotency-Key' => $request->idempotencyKey()])->post('/v1/payment_intents', [
            'amount' => $request->amount,
            'currency' => $request->currency,
            'customer' => $customer,
            'payment_method' => $token,
            'off_session' => 'true',
            'confirm' => 'true',
            'description' => $request->description,
            'metadata' => ['payment_id' => $request->payment->id, 'flow' => 'off_session'],
        ]);

        $intent = $response->successful() ? $response->json() : (array) $response->json('error.payment_intent');
        $reference = is_string($intent['id'] ?? null) ? $intent['id'] : null;

        if (! $response->successful()) {
            return $this->failure($response, 'card_declined', $reference);
        }

        return match ($intent['status'] ?? null) {
            'succeeded' => $this->collected($intent, $request->payment, $reference),
            'processing' => PaymentResult::pending((string) $reference),
            default => PaymentResult::failed('authentication_required', 'The payment needs the customer; it cannot be charged off-session.', $reference),
        };
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): RefundResult
    {
        $reference = (string) $payment->provider_reference;

        if (str_starts_with($reference, 'cs_')) {
            $reference = (string) ($this->object($this->http()->get("/v1/checkout/sessions/{$reference}"))['payment_intent'] ?? '');
        }

        // A repeat of the same refund (same payment, same refunded total) never refunds twice at Stripe.
        $response = $this->http()->withHeaders(['Idempotency-Key' => $this->refundKey($payment, $amount)])->post('/v1/refunds', array_filter([
            'payment_intent' => $reference,
            'amount' => $amount,
            'reason' => in_array($reason, ['duplicate', 'fraudulent', 'requested_by_customer'], true) ? $reason : null,
            'metadata' => ['payment_id' => $payment->id] + ($reason !== null ? ['reason' => mb_substr($reason, 0, 200)] : []),
        ], fn ($value) => $value !== null));

        $id = $response->json('id');

        if ($response->failed() || ! is_string($id)) {
            return RefundResult::failed((string) ($response->json('error.code') ?? 'refund_failed'), $this->clean((string) ($response->json('error.message') ?? 'Stripe refused the refund.')));
        }

        return match ($response->json('status')) {
            'succeeded' => RefundResult::succeeded($id),
            'failed', 'canceled' => RefundResult::failed((string) ($response->json('failure_reason') ?? 'refund_failed'), 'Stripe could not complete the refund.', $id),
            default => RefundResult::pending($id),
        };
    }

    /** Existing endpoints for this connection are replaced: Stripe shows a secret only when it creates one. */
    public function registerWebhook(string $url, ?string $replaces = null): WebhookRegistration
    {
        if ($problem = $this->keyProblem()) {
            throw GatewayException::registrationFailed($problem);
        }

        $existing = $this->http()->get('/v1/webhook_endpoints', ['limit' => 100]);
        $this->assertRegistrable($existing);

        foreach ((array) $existing->json('data') as $endpoint) {
            $id = $endpoint['id'] ?? null;
            $ours = ($endpoint['url'] ?? null) === $url || $id === $replaces || ($endpoint['metadata']['payment_gateway'] ?? null) === $this->connection->id;

            if (is_string($id) && $ours) {
                $this->removeWebhook($id);
            }
        }

        $response = $this->http()->post('/v1/webhook_endpoints', [
            'url' => $url,
            'enabled_events' => self::WEBHOOK_EVENTS,
            'api_version' => self::API_VERSION,
            'description' => 'Billing platform payment gateway '.$this->connection->id,
            'metadata' => ['payment_gateway' => $this->connection->id],
        ]);
        $this->assertRegistrable($response);

        $id = $response->json('id');
        $secret = $response->json('secret');

        if (! is_string($id) || ! is_string($secret) || ! str_starts_with($secret, 'whsec_') || $response->json('livemode') !== $this->connection->livemode) {
            throw GatewayException::registrationFailed('Stripe did not return a usable webhook endpoint.');
        }

        return new WebhookRegistration($id, ['webhook_secret' => $secret]);
    }

    public function removeWebhook(string $id): void
    {
        $response = $this->http()->delete('/v1/webhook_endpoints/'.rawurlencode($id));

        if ($response->failed() && $response->status() !== 404) {
            throw new RuntimeException("Stripe webhook endpoint removal failed with status {$response->status()}.");
        }
    }

    private function assertRegistrable(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw GatewayException::registrationFailed(match (true) {
            $response->status() === 401 => 'Stripe refused the secret key.',
            $response->status() === 403 || $response->json('error.type') === 'permission_error' => 'This Stripe key cannot manage webhook endpoints. Give the restricted key write access to Webhook Endpoints, or create the endpoint at Stripe yourself and paste its signing secret.',
            $response->serverError() => 'Stripe is unavailable; try again later.',
            default => 'Stripe refused the webhook endpoint: '.$this->clean((string) ($response->json('error.message') ?? 'unknown error')),
        });
    }

    /** The PaymentIntent is paid: compare what was collected with the payment; a difference is refunded and blocked. */
    private function collected(array $intent, Payment $payment, ?string $reference, ?string $callbackId = null): PaymentResult
    {
        $amount = (int) ($intent['amount_received'] ?? 0) ?: (int) ($intent['amount'] ?? 0);
        $currency = strtolower((string) ($intent['currency'] ?? ''));

        if (($intent['livemode'] ?? null) !== $this->connection->livemode) {
            throw new RuntimeException('Stripe returned an object of the other mode.');
        }

        if ($amount !== $payment->amount || $currency !== $payment->currency) {
            $refund = $this->http()->withHeaders(['Idempotency-Key' => "mismatch_{$intent['id']}"])->post('/v1/refunds', [
                'payment_intent' => $intent['id'],
                'metadata' => ['payment_id' => $payment->id, 'reason' => 'amount_mismatch'],
            ]);

            if ($refund->failed()) {
                throw new RuntimeException('Stripe refund of a mismatched payment failed.');
            }

            return PaymentResult::failed('amount_mismatch', 'The amount collected did not match the invoice and was refunded.', $reference, $payment->id, $callbackId);
        }

        $customer = is_string($intent['customer'] ?? null) ? $intent['customer'] : null;

        return PaymentResult::succeeded($reference, $amount, $currency, $payment->id, $callbackId, $this->savedMethod($intent), gatewayCustomer: $customer);
    }

    private function collectedByWebhook(string $intentId, string $paymentId, string $callbackId): ?PaymentResult
    {
        $payment = Payment::query()->where('payment_gateway_id', $this->connection->id)->find($paymentId);

        // Settled, unknown or other-connection payments need no Stripe call.
        if (! $payment || ($payment->status->isFinal() && $payment->status !== PaymentStatus::Canceled)) {
            return null;
        }

        $intent = $this->object($this->http()->get("/v1/payment_intents/{$intentId}", ['expand' => ['payment_method']]));

        if (($intent['metadata']['payment_id'] ?? null) !== $paymentId || ($intent['status'] ?? null) !== 'succeeded') {
            return null;
        }

        return $this->collected($intent, $payment, null, $callbackId);
    }

    /**
     * Refunds made in the Stripe dashboard (or any status change of one). The refund's own metadata names the payment
     * only when we issued it; otherwise the PaymentIntent does. A charge event lists its refunds, as the embedded list
     * is not part of newer API versions.
     *
     * @param  array<string, mixed>  $object
     */
    private function refundsByWebhook(string $type, array $object, string $callbackId): ?PaymentResult
    {
        $intentId = $object['payment_intent'] ?? null;
        $paymentId = $object['metadata']['payment_id'] ?? null;

        if (! is_string($paymentId) && is_string($intentId)) {
            $response = $this->http()->get("/v1/payment_intents/{$intentId}");

            if ($response->serverError()) {
                throw new RuntimeException("Stripe request failed with status {$response->status()}.");
            }

            $paymentId = $response->successful() ? $response->json('metadata.payment_id') : null;
        }

        if (! is_string($paymentId)) {
            return null;
        }

        $refunds = $type === 'charge.refunded'
            ? (array) ($this->object($this->http()->get('/v1/refunds', ['charge' => (string) ($object['id'] ?? ''), 'limit' => 100]))['data'] ?? [])
            : [$object];

        $notices = [];

        foreach ($refunds as $refund) {
            $status = match ($refund['status'] ?? null) {
                'succeeded' => RefundStatus::Succeeded,
                'pending', 'requires_action' => RefundStatus::Pending,
                'failed' => RefundStatus::Failed,
                'canceled' => RefundStatus::Canceled,
                default => null,
            };

            if ($status !== null && is_string($refund['id'] ?? null) && is_int($refund['amount'] ?? null) && ($refund['livemode'] ?? $this->connection->livemode) === $this->connection->livemode) {
                $notices[] = new RefundNotice($refund['id'], $refund['amount'], strtolower((string) ($refund['currency'] ?? '')), $status, is_string($refund['reason'] ?? null) ? $refund['reason'] : null);
            }
        }

        return $notices === [] ? null : PaymentResult::refunded($paymentId, $callbackId, $notices);
    }

    /** @return array<string, mixed>|null a reusable card, only when the customer agreed to save it */
    private function savedMethod(array $intent): ?array
    {
        $method = $intent['payment_method'] ?? null;

        if (($intent['setup_future_usage'] ?? null) !== 'off_session' || ! is_string($intent['customer'] ?? null) || ! is_array($method)) {
            return null;
        }

        return $this->methodDetails($method);
    }

    /** Only a card Stripe holds for a customer is mirrored: that needs the customer's consent or the merchant's attach. */
    private function methodByWebhook(string $type, string $id, string $callbackId): ?PaymentResult
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $id) || $this->keyProblem() !== null) {
            return null;
        }

        $notice = match ($type) {
            'customer.deleted' => $this->customerGone($id) ? new PaymentMethodNotice(PaymentMethodNotice::CUSTOMER_DELETED, $id) : null,
            'setup_intent.succeeded' => $this->setupIntentNotice($this->fetch("/v1/setup_intents/{$id}", ['expand' => ['payment_method']])),
            'checkout.session.completed' => $this->setupSessionNotice($this->fetch("/v1/checkout/sessions/{$id}", ['expand' => ['setup_intent.payment_method']])),
            default => $this->methodNotice($this->fetch("/v1/payment_methods/{$id}")),
        };

        return $notice ? PaymentResult::paymentMethod($notice, $callbackId) : null;
    }

    /** @param  array<string, mixed>|null  $method  a PaymentMethod as Stripe holds it now */
    private function methodNotice(?array $method): ?PaymentMethodNotice
    {
        $details = $method ? $this->methodDetails($method) : null;
        $customer = $method['customer'] ?? null;

        return match (true) {
            $details === null => null,
            ! is_string($customer) => new PaymentMethodNotice(PaymentMethodNotice::DETACHED, $details['token']),
            default => new PaymentMethodNotice(PaymentMethodNotice::ATTACHED, $details['token'], $customer, $this->customerHint($customer), $details),
        };
    }

    /** @param  array<string, mixed>|null  $intent  a SetupIntent with its payment_method expanded */
    private function setupIntentNotice(?array $intent, ?string $sessionReference = null): ?PaymentMethodNotice
    {
        $method = $intent['payment_method'] ?? null;
        $details = is_array($method) ? $this->methodDetails($method) : null;
        $customer = $intent['customer'] ?? $method['customer'] ?? null;
        $session = $intent['metadata']['checkout_session'] ?? null;

        if (($intent['status'] ?? null) !== 'succeeded' || ($intent['usage'] ?? 'off_session') !== 'off_session' || $details === null || ! is_string($customer)) {
            return null;
        }

        return new PaymentMethodNotice(PaymentMethodNotice::ATTACHED, $details['token'], $customer, $this->customerHint($customer), $details, 'setup', is_string($session) ? $session : null, $sessionReference);
    }

    /** @param  array<string, mixed>|null  $session  a mode=setup Checkout Session with setup_intent.payment_method expanded */
    private function setupSessionNotice(?array $session): ?PaymentMethodNotice
    {
        if (($session['mode'] ?? null) !== 'setup' || ($session['status'] ?? null) !== 'complete' || ! is_array($session['setup_intent'] ?? null) || ! is_string($session['id'] ?? null)) {
            return null;
        }

        // The session's own metadata names our session; the SetupIntent's customer is the session's.
        $intent = ['metadata' => ['checkout_session' => $session['metadata']['checkout_session'] ?? null], 'customer' => $session['customer'] ?? null] + $session['setup_intent'];

        return $this->setupIntentNotice($intent, $session['id']);
    }

    /** A deleted Stripe customer answers {deleted: true} (without livemode); one this account never had answers 404. */
    private function customerGone(string $id): bool
    {
        $response = $this->http()->get("/v1/customers/{$id}");

        if ($response->status() === 404) {
            return true;
        }

        return ($this->object($response)['deleted'] ?? false) === true;
    }

    private function mappedCustomerGone(string $id): bool
    {
        try {
            return $this->customerGone($id);
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Our cus_ id from the Stripe customer itself, only needed while the connection does not know that customer. */
    private function customerHint(string $customer): ?string
    {
        if ($this->connection->id === null || app(GatewayCustomers::class)->customerId($this->connection->id, $customer) !== null || ! preg_match('/^[A-Za-z0-9_]+$/', $customer)) {
            return null;
        }

        $ours = ($this->fetch("/v1/customers/{$customer}") ?? [])['metadata']['billing_customer'] ?? null;

        return is_string($ours) && str_starts_with($ours, 'cus_') ? $ours : null;
    }

    /**
     * @param  array<string, mixed>  $method  a Stripe PaymentMethod
     * @return array<string, mixed>|null only cards, which renewals can charge off-session
     */
    private function methodDetails(array $method): ?array
    {
        if (! is_string($method['id'] ?? null) || ! str_starts_with($method['id'], 'pm_') || ($method['type'] ?? 'card') !== 'card') {
            return null;
        }

        $card = (array) ($method['card'] ?? []);
        $billing = array_filter((array) ($method['billing_details'] ?? []), fn ($v) => $v !== null && $v !== []);

        if (isset($billing['address'])) {
            $billing['address'] = array_filter((array) $billing['address'], fn ($v) => $v !== null);
        }

        return array_filter([
            'type' => 'card',
            'token' => $method['id'],
            'card' => isset($card['last4']) ? [
                'brand' => (string) ($card['brand'] ?? 'card'),
                'last4' => (string) $card['last4'],
                'exp_month' => (int) $card['exp_month'],
                'exp_year' => (int) $card['exp_year'],
            ] : null,
            'billing_details' => $billing ?: null,
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> the verified event */
    private function authenticate(Request $request): array
    {
        $secret = $this->connection->credential('webhook_secret');
        $parts = [];

        foreach (explode(',', (string) $request->header('Stripe-Signature')) as $pair) {
            [$key, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$key][] = $value;
        }

        $timestamp = (string) ($parts['t'][0] ?? '');
        $valid = false;

        if ($secret !== null && ctype_digit($timestamp) && abs(now()->timestamp - (int) $timestamp) <= self::TOLERANCE) {
            $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

            foreach ($parts['v1'] ?? [] as $candidate) {
                $valid = hash_equals($expected, $candidate) || $valid;
            }
        }

        $event = $valid ? json_decode($request->getContent(), true) : null;

        if (! is_array($event)) {
            throw GatewayException::invalidSignature();
        }

        return $event;
    }

    /** The key must belong to the connection mode, so a test connection can never touch live money or the reverse. */
    private function keyProblem(): ?string
    {
        $key = (string) $this->connection->credential('secret_key');
        $mode = $this->connection->livemode ? 'live' : 'test';

        return preg_match("/^(sk|rk)_{$mode}_/", $key) ? null : "The Stripe secret key is not a {$mode} mode key.";
    }

    /**
     * A Stripe object of this connection's mode, or null when it does not exist (404) or is of the other mode.
     *
     * @return array<string, mixed>|null
     */
    private function fetch(string $path, array $query = []): ?array
    {
        $response = $this->http()->get($path, $query);

        if ($response->status() === 404) {
            return null;
        }

        $body = $this->object($response);

        return ($body['livemode'] ?? null) === $this->connection->livemode ? $body : null;
    }

    /** @return array<string, mixed> */
    private function object(Response $response): array
    {
        $body = $response->json();

        if ($response->failed() || ! is_array($body)) {
            throw new RuntimeException("Stripe request failed with status {$response->status()}.");
        }

        return $body;
    }

    private function failure(Response $response, string $fallback, ?string $reference = null): PaymentResult
    {
        $error = (array) $response->json('error');
        $code = (string) ($error['code'] ?? $error['type'] ?? $fallback);
        $message = in_array($error['type'] ?? null, ['card_error', 'invalid_request_error'], true) && $response->status() !== 401
            ? $this->clean((string) ($error['message'] ?? '')) : '';

        return PaymentResult::failed($code, $message !== '' ? $message : 'Stripe could not process the payment.', $reference);
    }

    /** Stripe messages can echo a redacted key; keep them short and free of it. */
    private function clean(string $message): string
    {
        $key = (string) $this->connection->credential('secret_key');

        return mb_substr($key !== '' ? str_replace($key, '[hidden]', $message) : $message, 0, 250);
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withToken((string) $this->connection->credential('secret_key'))
            ->withHeaders(['Stripe-Version' => self::API_VERSION])
            ->asForm()
            ->acceptJson()
            ->timeout(20);
    }
}
