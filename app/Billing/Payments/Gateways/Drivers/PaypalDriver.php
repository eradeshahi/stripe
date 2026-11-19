<?php

namespace App\Billing\Payments\Gateways\Drivers;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\Gateways\CredentialField;
use App\Billing\Payments\Gateways\GatewayAmount;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\PaymentMethodNotice;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\Gateways\RefundNotice;
use App\Billing\Payments\Gateways\RefundResult;
use App\Billing\Payments\Gateways\WebhookRegistration;
use App\Billing\Payments\PaymentResult;
use App\Billing\Payments\RefundStatus;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * PayPal Orders v2 (intent CAPTURE): create an order, send the customer to the approve link, capture on return.
 * The browser's ?token= only names the order; the capture response (or a signature-verified webhook) decides.
 * With the connection's `vault` option on, automatically collected invoices also save the PayPal account (vault
 * through Orders v2) and renewals are charged with its vault id, without the customer.
 */
class PaypalDriver extends AbstractGatewayDriver
{
    private const LIVE = 'https://api-m.paypal.com';

    private const SANDBOX = 'https://api-m.sandbox.paypal.com';

    /** PayPal takes whole units only; our minor unit is 1/100 for these (jpy is already zero-decimal). */
    private const WHOLE_UNIT = ['huf', 'twd'];

    /** Capture refusals that are the customer's or the funding source's, not ours: a failed attempt. */
    private const DECLINES = ['INSTRUMENT_DECLINED', 'TRANSACTION_REFUSED', 'PAYEE_ACCOUNT_RESTRICTED', 'PAYER_CANNOT_PAY'];

    private const VAULT_ON = ['on', 'true', 'yes', '1'];

    public const WEBHOOK_EVENTS = [
        'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.PENDING',
        'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED', 'VAULT.PAYMENT-TOKEN.CREATED', 'VAULT.PAYMENT-TOKEN.DELETED',
    ];

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'paypal',
            label: 'PayPal',
            credentials: [
                new CredentialField('client_id', 'Client ID', secret: false),
                new CredentialField('client_secret', 'Client secret'),
                new CredentialField('webhook_id', 'Webhook ID', secret: false, required: false, help: 'Leave empty: the webhook is created in your PayPal app with these credentials and its ID stored here. Enter an ID only for a webhook you created yourself.', fromRegistration: true),
                new CredentialField('vault', 'Save PayPal accounts for renewals', secret: false, required: false, help: 'Enter "on" once PayPal has enabled Vault for this REST app: automatically collected invoices then save the PayPal account and renewals are charged without the customer. Empty: checkout only.'),
            ],
            currencies: ['aud', 'brl', 'cad', 'chf', 'cny', 'czk', 'dkk', 'eur', 'gbp', 'hkd', 'huf', 'ils', 'jpy', 'mxn', 'myr', 'nok', 'nzd', 'php', 'pln', 'sek', 'sgd', 'thb', 'twd', 'usd'],
            minimumAmounts: ['huf' => 100, 'twd' => 100],
            capabilities: [
                GatewayCapability::Redirect, GatewayCapability::ReturnVerify, GatewayCapability::Webhook,
                GatewayCapability::OffSession, GatewayCapability::Refunds, GatewayCapability::RefundWebhooks,
                GatewayCapability::WebhookRegistration,
            ],
            description: 'International PayPal checkout (cards and PayPal balance) through the Orders API; with Vault on, saved PayPal accounts are charged for renewals.',
            sandbox: true,
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $value = $this->decimal($request->amount, $request->currency);

        if ($value === null || $request->returnUrl === null) {
            return PaymentResult::failed('amount_not_supported', 'PayPal cannot collect this amount in this currency.');
        }

        $paypal = ['experience_context' => [
            'user_action' => 'PAY_NOW',
            'shipping_preference' => 'NO_SHIPPING',
            'return_url' => $request->returnUrl,
            'cancel_url' => $request->cancelUrl ?? $request->returnUrl,
        ]];

        // As Stripe's setup_future_usage: only invoices collected automatically ask to keep the account for renewals.
        if ($this->vaulting() && $request->invoice->collection_method === CollectionMethod::ChargeAutomatically) {
            $paypal['attributes'] = ['vault' => ['store_in_vault' => 'ON_SUCCESS', 'usage_type' => 'MERCHANT', 'customer_type' => 'CONSUMER']];
        }

        $response = $this->send('post', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [$this->unit($request, $value)],
            'payment_source' => ['paypal' => $paypal],
        ], ['PayPal-Request-Id' => $request->idempotencyKey()]);

        $link = collect((array) $response->json('links'))->first(fn ($l) => in_array($l['rel'] ?? null, ['payer-action', 'approve'], true));
        $approve = $link['href'] ?? null;

        // The customer is only ever sent to PayPal itself, whatever the answer names.
        $host = is_string($approve) ? strtolower((string) parse_url($approve, PHP_URL_HOST)) : '';

        if (! $response->successful() || ! is_string($response->json('id')) || ! ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'))) {
            return PaymentResult::failed('gateway_error', 'PayPal refused to create the order.');
        }

        return PaymentResult::requiresAction(PaymentRedirect::get($approve), $response->json('id'));
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return $this->vaulting() && $method?->provider === 'paypal' && (string) $method->provider_reference !== '';
    }

    /**
     * Renewal: an order paid with the saved vault id, which PayPal completes at once. A payer who must approve again
     * (PAYER_ACTION_REQUIRED) cannot be asked here: authentication_required, the customer pays on the hosted invoice.
     */
    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        $value = $this->decimal($request->amount, $request->currency);

        if ($value === null || ! $this->canChargeOffSession($method)) {
            return PaymentResult::failed('payment_method_unavailable', 'The saved PayPal account cannot be charged for this amount.');
        }

        $response = $this->send('post', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [$this->unit($request, $value)],
            'payment_source' => ['paypal' => ['vault_id' => $method->provider_reference]],
        ], ['PayPal-Request-Id' => $request->idempotencyKey()]);

        if ($response->serverError()) {
            throw new RuntimeException('PayPal order creation failed.');
        }

        $body = (array) $response->json();
        $order = is_string($body['id'] ?? null) ? $body['id'] : null;
        $issue = $response->json('details.0.issue');

        if (! $response->successful() || $order === null) {
            return match (true) {
                $issue === 'PAYER_ACTION_REQUIRED' => $this->needsCustomer($order),
                in_array($issue, self::DECLINES, true) => PaymentResult::failed(strtolower($issue), 'PayPal declined the payment.', $order),
                default => PaymentResult::failed(is_string($issue) ? strtolower($issue) : 'gateway_error', 'PayPal refused the payment.', $order),
            };
        }

        $captured = $body['purchase_units'][0]['payments']['captures'][0] ?? null;

        return match (true) {
            is_array($captured) => $this->fromCapture($captured, $order, $request->payment, body: $body),
            ($body['status'] ?? null) === 'APPROVED' => $this->capture($request->payment, $order),
            ($body['status'] ?? null) === 'PAYER_ACTION_REQUIRED' => $this->needsCustomer($order),
            default => PaymentResult::failed('gateway_error', 'PayPal did not complete the payment.', $order),
        };
    }

    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $order = (string) $payment->provider_reference;
        $token = $request->input('token');

        // The query only identifies the order; one that is not ours changes nothing.
        if ($order === '' || (is_string($token) && $token !== '' && $token !== $order)) {
            return PaymentResult::pending($order);
        }

        return $this->capture($payment, $order);
    }

    /**
     * Reconciliation: read the order; an order the customer approved but never came back from is captured now, with
     * the same PayPal-Request-Id as the return, so a capture racing the customer's return is not repeated.
     */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        $order = (string) $payment->provider_reference;

        if ($order === '') {
            return null;
        }

        $get = $this->send('get', "/v2/checkout/orders/{$order}");

        if ($get->status() === 404) {
            return null;
        }

        if (! $get->successful()) {
            throw new RuntimeException('PayPal order lookup failed.');
        }

        $captured = $get->json('purchase_units.0.payments.captures.0');

        return match (true) {
            is_array($captured) => $this->fromCapture($captured, $order, $payment, body: (array) $get->json()),
            $get->json('status') === 'APPROVED' => $this->capture($payment, $order),
            $get->json('status') === 'VOIDED' => PaymentResult::canceled($order),
            default => null,
        };
    }

    private function capture(Payment $payment, string $order): PaymentResult
    {
        $capture = $this->send('post', "/v2/checkout/orders/{$order}/capture", null, ['PayPal-Request-Id' => $payment->id]);

        if (! $capture->successful() && in_array($capture->json('details.0.issue'), self::DECLINES, true)) {
            return PaymentResult::failed(strtolower((string) $capture->json('details.0.issue')), 'PayPal declined the payment.', $order);
        }

        if ($capture->successful()) {
            $body = $capture->json();
        } else {
            // Already captured, not approved yet or voided: the order itself tells which.
            $get = $this->send('get', "/v2/checkout/orders/{$order}");

            if (! $get->successful()) {
                throw new RuntimeException('PayPal order lookup failed.');
            }

            $body = $get->json();
        }

        $captured = $body['purchase_units'][0]['payments']['captures'][0] ?? null;

        if (is_array($captured)) {
            return $this->fromCapture($captured, $order, $payment, body: $body);
        }

        return ($body['status'] ?? null) === 'VOIDED' ? PaymentResult::canceled($order) : PaymentResult::pending($order);
    }

    public function verifyWebhook(Request $request): ?PaymentResult
    {
        $this->assertSigned($request);

        $event = json_decode($request->getContent(), true);
        $resource = is_array($event) ? ($event['resource'] ?? null) : null;
        $type = is_array($event) ? ($event['event_type'] ?? null) : null;

        // The payer removed the saved account at PayPal (or the token was deleted there): renewals can no longer use it.
        if ($type === 'VAULT.PAYMENT-TOKEN.DELETED') {
            return is_string($resource['id'] ?? null) && is_string($event['id'] ?? null) && $event['id'] !== ''
                ? PaymentResult::paymentMethodDeleted($resource['id'], $event['id'])
                : null;
        }

        if ($type === 'VAULT.PAYMENT-TOKEN.CREATED') {
            return is_string($resource['id'] ?? null) && is_string($event['id'] ?? null) && $event['id'] !== '' ? $this->vaultedByWebhook($resource['id'], $event['id']) : null;
        }

        if (is_array($resource) && in_array($type, ['PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED'], true)) {
            return $this->refundByWebhook($resource, (string) ($event['id'] ?? ''));
        }

        // Other events do not settle a payment.
        if (! is_array($resource) || ! in_array($type, ['PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.PENDING'], true)) {
            return null;
        }

        $order = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
        $payment = is_string($order) ? Payment::query()->where('payment_gateway_id', $this->connection->id)->where('provider_reference', $order)->first() : null;

        return $payment ? $this->fromCapture($resource, $order, $payment, (string) ($event['id'] ?? '')) : null;
    }

    /**
     * The resource is the refund (or reversal) itself. It names the order only sometimes; otherwise its "up" link
     * leads to the capture, which does. Only the capture id is taken from the link, never its host.
     *
     * @param  array<string, mixed>  $refund
     */
    private function refundByWebhook(array $refund, string $callbackId): ?PaymentResult
    {
        $status = match ($refund['status'] ?? null) {
            'COMPLETED', 'REVERSED' => RefundStatus::Succeeded,
            'PENDING' => RefundStatus::Pending,
            'FAILED' => RefundStatus::Failed,
            'CANCELLED' => RefundStatus::Canceled,
            default => null,
        };
        $currency = strtolower((string) ($refund['amount']['currency_code'] ?? ''));
        $amount = $currency !== '' ? GatewayAmount::fromDecimal((string) ($refund['amount']['value'] ?? ''), $currency) : null;
        $order = $refund['supplementary_data']['related_ids']['order_id'] ?? null;

        if ($status === null || $callbackId === '' || ! is_string($refund['id'] ?? null) || $amount === null) {
            return null;
        }

        if (! is_string($order)) {
            $up = collect($refund['links'] ?? [])->first(fn ($link) => ($link['rel'] ?? null) === 'up');

            if (! is_string($up['href'] ?? null) || ! preg_match('#/v2/payments/captures/([A-Za-z0-9_-]+)$#', $up['href'], $match)) {
                return null;
            }

            $capture = $this->send('get', "/v2/payments/captures/{$match[1]}");

            if ($capture->serverError()) {
                throw new RuntimeException('PayPal capture lookup failed.');
            }

            $order = $capture->successful() ? $capture->json('supplementary_data.related_ids.order_id') : null;
        }

        $payment = is_string($order) ? Payment::query()->where('payment_gateway_id', $this->connection->id)->where('provider_reference', $order)->first() : null;

        return $payment ? PaymentResult::refunded($payment->id, $callbackId, [new RefundNotice($refund['id'], $amount, $currency, $status)]) : null;
    }

    /** Card tokens are not mirrored: renewals charge PayPal accounts only. */
    private function vaultedByWebhook(string $token, string $callbackId): ?PaymentResult
    {
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            return null;
        }

        $response = $this->send('get', "/v3/vault/payment-tokens/{$token}");

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new RuntimeException('PayPal payment token lookup failed.');
        }

        $paypal = $response->json('payment_source.paypal');
        $customer = $response->json('customer.id');

        if (! is_array($paypal) || ! is_string($customer) || $customer === '' || $response->json('id') !== $token) {
            return null;
        }

        return PaymentResult::paymentMethod(new PaymentMethodNotice(PaymentMethodNotice::ATTACHED, $token, $customer, details: $this->paypalAccount($token, $paypal)), $callbackId);
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): RefundResult
    {
        $currency = $payment->collectedCurrency();
        $value = $this->decimal($amount, $currency);
        $order = $this->send('get', "/v2/checkout/orders/{$payment->provider_reference}");
        $capture = collect($order->json('purchase_units.0.payments.captures') ?? [])->first(fn ($c) => in_array($c['status'] ?? null, ['COMPLETED', 'PARTIALLY_REFUNDED'], true));

        if ($value === null || ! is_string($capture['id'] ?? null)) {
            return RefundResult::failed('refund_not_possible', 'PayPal has no refundable capture for this payment.');
        }

        $response = $this->send('post', "/v2/payments/captures/{$capture['id']}/refund", array_filter([
            'amount' => ['currency_code' => strtoupper($currency), 'value' => $value],
            'note_to_payer' => $reason ? Str::limit($reason, 255, '') : null,
        ]), ['PayPal-Request-Id' => $this->refundKey($payment, $amount)]);

        $id = $response->json('id');

        return match (true) {
            ! $response->successful() || ! is_string($id) => RefundResult::failed(strtolower((string) ($response->json('details.0.issue') ?? 'refund_declined')), 'PayPal declined the refund.'),
            $response->json('status') === 'COMPLETED' => RefundResult::succeeded($id),
            $response->json('status') === 'PENDING' => RefundResult::pending($id),
            default => RefundResult::failed('refund_declined', 'PayPal declined the refund.', $id),
        };
    }

    /** PayPal refuses a second webhook for the same URL in one app, so an existing one is removed first. */
    public function registerWebhook(string $url, ?string $replaces = null): WebhookRegistration
    {
        try {
            $existing = $this->send('get', '/v1/notifications/webhooks');
            $this->assertRegistrable($existing);

            foreach ((array) $existing->json('webhooks') as $webhook) {
                if (is_string($webhook['id'] ?? null) && (($webhook['url'] ?? null) === $url || $webhook['id'] === $replaces)) {
                    $this->removeWebhook($webhook['id']);
                }
            }

            $response = $this->send('post', '/v1/notifications/webhooks', [
                'url' => $url,
                'event_types' => array_map(fn (string $name) => ['name' => $name], self::WEBHOOK_EVENTS),
            ]);
        } catch (RuntimeException $e) {
            throw $e instanceof GatewayException ? $e : GatewayException::registrationFailed('PayPal refused the client ID or secret, or is unavailable.');
        }

        $this->assertRegistrable($response);
        $id = $response->json('id');

        if (! is_string($id) || $id === '') {
            throw GatewayException::registrationFailed('PayPal did not return a webhook ID.');
        }

        return new WebhookRegistration($id, ['webhook_id' => $id]);
    }

    public function removeWebhook(string $id): void
    {
        $response = $this->send('delete', '/v1/notifications/webhooks/'.rawurlencode($id));

        if ($response->failed() && $response->status() !== 404) {
            throw new RuntimeException("PayPal webhook removal failed with status {$response->status()}.");
        }
    }

    private function assertRegistrable(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $issue = $response->json('name') ?? $response->json('details.0.issue');

        throw GatewayException::registrationFailed(match (true) {
            $response->status() === 401 || $response->status() === 403 => 'PayPal did not allow these credentials to manage webhooks.',
            $issue === 'WEBHOOK_NUMBER_LIMIT_EXCEEDED' => 'The PayPal app already has the most webhooks it may have; delete one there and try again.',
            $issue === 'INVALID_PARAMETER_SYNTAX' || $issue === 'VALIDATION_ERROR' => 'PayPal refused the webhook URL; it must be a public https address.',
            $response->serverError() => 'PayPal is unavailable; try again later.',
            default => 'PayPal refused the webhook'.(is_string($issue) ? " ({$issue})." : '.'),
        });
    }

    /**
     * A completed capture for the wrong amount is refunded at once and never settles the invoice. $body is the order,
     * when known: a PayPal account vaulted with it is saved on the customer (the vault id is the token).
     *
     * @param  array<string, mixed>  $capture
     * @param  array<string, mixed>  $body
     */
    private function fromCapture(array $capture, string $order, Payment $payment, ?string $eventId = null, array $body = []): PaymentResult
    {
        $custom = is_string($capture['custom_id'] ?? null) ? $capture['custom_id'] : null;
        $callback = $eventId !== null && $eventId !== '' ? $eventId : null;

        switch ($capture['status'] ?? null) {
            case 'COMPLETED':
            case 'PARTIALLY_REFUNDED':
                $currency = strtolower((string) ($capture['amount']['currency_code'] ?? ''));
                $amount = GatewayAmount::fromDecimal((string) ($capture['amount']['value'] ?? ''), $currency);

                if ($amount !== $payment->amount || $currency !== $payment->currency) {
                    // Money we will not keep must go back; if PayPal refuses now, throw so a reload or webhook retry repeats it.
                    $refund = is_string($capture['id'] ?? null)
                        ? $this->send('post', "/v2/payments/captures/{$capture['id']}/refund", null, ['PayPal-Request-Id' => "{$payment->id}-mismatch"])
                        : null;

                    if (! $refund?->successful()) {
                        throw new RuntimeException('PayPal refund of a mismatched capture failed.');
                    }

                    return PaymentResult::failed('amount_mismatch', 'PayPal collected another amount; it was refunded.', $order, $custom, $callback);
                }

                [$method, $details, $customer] = $this->vaulted($body);

                return PaymentResult::succeeded($order, $amount, $currency, $custom, $callback, $method, $details, $customer);
            case 'PENDING':
                return PaymentResult::pending($order);
            default:
                return PaymentResult::failed('capture_'.strtolower((string) ($capture['status'] ?? 'failed')), 'PayPal did not complete the payment.', $order, $custom, $callback);
        }
    }

    /**
     * The vault PayPal created with this order; only a VAULTED one can be charged now (APPROVED is still being made,
     * and arrives as VAULT.PAYMENT-TOKEN.CREATED). The PayPal customer is returned either way, for that event.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: ?array<string, mixed>, 1: ?array<string, string>, 2: ?string} the payment method, the payment's details, the PayPal customer
     */
    private function vaulted(array $body): array
    {
        $paypal = (array) ($body['payment_source']['paypal'] ?? []);
        $vault = (array) ($paypal['attributes']['vault'] ?? []);
        $customer = $vault['customer']['id'] ?? null;
        $customer = is_string($customer) && $customer !== '' ? $customer : null;

        if (($vault['status'] ?? null) !== 'VAULTED' || ! is_string($vault['id'] ?? null) || $vault['id'] === '') {
            return [null, null, $customer];
        }

        return [$this->paypalAccount($vault['id'], $paypal), $customer ? ['paypal_customer_id' => $customer] : null, $customer];
    }

    /**
     * @param  array<string, mixed>  $paypal  payment_source.paypal of an order or a vault token
     * @return array<string, mixed>
     */
    private function paypalAccount(string $token, array $paypal): array
    {
        $name = trim(implode(' ', array_filter([$paypal['name']['given_name'] ?? null, $paypal['name']['surname'] ?? null], 'is_string')));
        $billing = array_filter(['name' => $name, 'email' => $paypal['email_address'] ?? null], fn ($v) => is_string($v) && $v !== '');

        return array_filter(['type' => 'external', 'token' => $token, 'billing_details' => $billing ?: null]);
    }

    private function needsCustomer(?string $order): PaymentResult
    {
        return PaymentResult::failed('authentication_required', 'PayPal needs the customer to approve this payment; it cannot be charged off-session.', $order);
    }

    /** @return array<string, mixed> */
    private function unit(PaymentRequest $request, string $value): array
    {
        return [
            'reference_id' => $request->payment->id,
            'custom_id' => $request->payment->id,
            'description' => Str::limit($request->description, 127, ''),
            'amount' => ['currency_code' => strtoupper($request->currency), 'value' => $value],
        ];
    }

    private function vaulting(): bool
    {
        return in_array(strtolower(trim((string) $this->connection->credential('vault'))), self::VAULT_ON, true);
    }

    /** Asks PayPal to verify the signature of the raw body with this connection's webhook id. */
    private function assertSigned(Request $request): void
    {
        $webhookId = $this->connection->credential('webhook_id');
        $headers = array_map(fn (string $h) => (string) $request->header($h), [
            'auth_algo' => 'PAYPAL-AUTH-ALGO', 'cert_url' => 'PAYPAL-CERT-URL', 'transmission_id' => 'PAYPAL-TRANSMISSION-ID',
            'transmission_sig' => 'PAYPAL-TRANSMISSION-SIG', 'transmission_time' => 'PAYPAL-TRANSMISSION-TIME',
        ]);

        if ($webhookId === null || in_array('', $headers, true) || json_decode($request->getContent()) === null) {
            throw GatewayException::invalidSignature();
        }

        // The event is embedded as received: re-encoding it could change what was signed.
        $body = json_encode($headers + ['webhook_id' => $webhookId], JSON_UNESCAPED_SLASHES);
        $body = substr($body, 0, -1).',"webhook_event":'.$request->getContent().'}';

        $response = $this->send('post', '/v1/notifications/verify-webhook-signature', null, [], $body);

        if ($response->serverError()) {
            throw new RuntimeException('PayPal signature verification is unavailable.');
        }

        if ($response->json('verification_status') !== 'SUCCESS') {
            throw GatewayException::invalidSignature();
        }
    }

    /** Whole-unit currencies must not carry cents; null when the amount cannot be sent exactly. */
    private function decimal(int $minor, string $currency): ?string
    {
        if (in_array(strtolower($currency), self::WHOLE_UNIT, true)) {
            return $minor % 100 === 0 ? (string) intdiv($minor, 100) : null;
        }

        return GatewayAmount::toDecimal($minor, $currency);
    }

    /** @param  array<string, mixed>|null  $json */
    private function send(string $method, string $path, ?array $json = null, array $headers = [], ?string $raw = null): Response
    {
        for ($attempt = 0; ; $attempt++) {
            $http = $this->http($this->token($attempt > 0))->withHeaders($headers);
            $response = match ($method) {
                'get' => $http->get($path),
                'delete' => $http->delete($path),
                default => $http->withBody($raw ?? json_encode($json ?: new stdClass, JSON_UNESCAPED_SLASHES), 'application/json')->post($path),
            };

            if ($response->status() !== 401 || $attempt > 0) {
                return $response;
            }
        }
    }

    private function http(?string $token = null): PendingRequest
    {
        $http = Http::baseUrl($this->connection->livemode ? self::LIVE : self::SANDBOX)->acceptJson()->timeout(20);

        return $token === null ? $http : $http->withToken($token);
    }

    /** OAuth2 client-credentials token, cached per credentials and mode (encrypted, never logged). */
    private function token(bool $fresh = false): string
    {
        $id = $this->connection->credential('client_id');
        $secret = $this->connection->credential('client_secret');

        if ($id === null || $secret === null) {
            throw new RuntimeException('PayPal credentials are incomplete.');
        }

        $key = 'paypal:token:'.hash('sha256', ($this->connection->livemode ? 'live' : 'test')."|{$id}|{$secret}");

        if (! $fresh && is_string($cached = Cache::get($key))) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
            }
        }

        $response = $this->http()->withBasicAuth($id, $secret)->asForm()->post('/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token)) {
            throw new RuntimeException('PayPal authentication failed.');
        }

        Cache::put($key, Crypt::encryptString($token), max(60, (int) $response->json('expires_in', 300) - 120));

        return $token;
    }
}
