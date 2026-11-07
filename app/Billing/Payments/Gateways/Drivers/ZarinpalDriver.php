<?php

namespace App\Billing\Payments\Gateways\Drivers;

use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\Gateways\CredentialField;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\PaymentResult;
use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Zarinpal (Iran), API v4: payment request, StartPay redirect, GET return (?Authority=&Status=), server-side verify.
 * No webhook, no tokens for off-session charges, and refunds stay record-only (Zarinpal's refund API needs a
 * separate OAuth access token, not the merchant id).
 */
class ZarinpalDriver extends AbstractGatewayDriver
{
    private const LIVE = 'https://payment.zarinpal.com';

    private const SANDBOX = 'https://sandbox.zarinpal.com';

    /** Zarinpal error code => our failure_code. Anything else becomes zarinpal_<code>. */
    private const CODES = [
        -9 => 'invalid_request', -10 => 'merchant_ip_not_allowed', -11 => 'merchant_inactive', -12 => 'too_many_attempts',
        -15 => 'merchant_suspended', -16 => 'merchant_level_too_low', -50 => 'amount_mismatch', -51 => 'payment_failed',
        -52 => 'gateway_unexpected_error', -53 => 'authority_merchant_mismatch', -54 => 'authority_invalid',
    ];

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'zarinpal',
            label: __('Zarinpal'),
            credentials: [new CredentialField('merchant_id', __('Merchant ID'), help: __('The 36-character merchant code of the gateway in the Zarinpal panel.'))],
            currencies: ['irr', 'irt'],
            minimumAmounts: ['irr' => 10000, 'irt' => 1000],
            capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify],
            description: __('Online payment with Shetab cards through the Zarinpal gateway.'),
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $metadata = array_filter([
            'mobile' => $this->mobile($request->customerPhone),
            'email' => filter_var($request->customerEmail, FILTER_VALIDATE_EMAIL) ?: null,
            'order_id' => $request->invoice->number ?? $request->invoice->id,
        ]);

        $body = $this->call('/pg/v4/payment/request.json', [
            'merchant_id' => $this->connection->credential('merchant_id'),
            'amount' => $request->amount,
            'currency' => strtoupper($request->currency),
            'callback_url' => $request->returnUrl,
            'description' => $request->description,
            'metadata' => $metadata,
        ]);

        $authority = $body['data']['authority'] ?? null;

        if (($body['data']['code'] ?? null) !== 100 || ! is_string($authority) || $authority === '') {
            return $this->error($body, 'zarinpal_refused');
        }

        return PaymentResult::requiresAction(PaymentRedirect::get($this->base().'/pg/StartPay/'.$authority), $authority);
    }

    /** The browser only names the Authority and a status; verify decides. A non-success after NOK means the customer gave up. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $authority = $request->query('Authority', $request->input('Authority'));

        if (! is_string($authority) || $authority !== $payment->provider_reference) {
            // Not this payment: leave it untouched (a forged return must not fail a real one).
            return PaymentResult::pending((string) $payment->provider_reference);
        }

        $cancelled = strtoupper((string) $request->query('Status', $request->input('Status'))) !== 'OK';

        $body = $this->verify($payment, $authority);

        if ($this->verified($body)) {
            return PaymentResult::succeeded($authority, $payment->amount, $payment->currency);
        }

        return $cancelled ? PaymentResult::canceled($authority) : $this->error($body, 'zarinpal_unverified', $authority);
    }

    /**
     * Reconciliation: inquiry first, so an authority the customer is still paying is never verified early; only a
     * paid (or already verified) one is verified. Anything else decides nothing.
     */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        $authority = (string) $payment->provider_reference;

        if ($authority === '') {
            return null;
        }

        $inquiry = $this->call('/pg/v4/payment/inquiry.json', [
            'merchant_id' => $this->connection->credential('merchant_id'),
            'authority' => $authority,
        ]);

        if (! in_array($inquiry['data']['status'] ?? null, ['PAID', 'VERIFIED'], true)) {
            return null;
        }

        return $this->verified($this->verify($payment, $authority))
            ? PaymentResult::succeeded($authority, $payment->amount, $payment->currency)
            : null;
    }

    /** @return array<string, mixed> */
    private function verify(Payment $payment, string $authority): array
    {
        return $this->call('/pg/v4/payment/verify.json', [
            'merchant_id' => $this->connection->credential('merchant_id'),
            'amount' => $payment->amount,
            'authority' => $authority,
        ]);
    }

    /** 100 = verified now, 101 = already verified earlier: both mean the money was captured. */
    private function verified(array $body): bool
    {
        return in_array($body['data']['code'] ?? null, [100, 101], true);
    }

    /** Gateway answers (even 4xx carrying an errors object) are data; outages throw so the core reports them. */
    private function call(string $path, array $payload): array
    {
        $response = $this->http()->post($path, $payload);

        if ($response->serverError()) {
            $response->throw();
        }

        return $response->json() ?? [];
    }

    private function error(array $body, string $fallback, ?string $reference = null): PaymentResult
    {
        $code = $body['errors']['code'] ?? $body['data']['code'] ?? null;
        $failure = is_int($code) ? (self::CODES[$code] ?? 'zarinpal_'.abs($code)) : $fallback;
        $message = is_string($body['errors']['message'] ?? null) ? $body['errors']['message'] : 'Zarinpal refused the payment.';

        return PaymentResult::failed($failure, $message, $reference);
    }

    /** Zarinpal rejects the whole request on a malformed mobile: send 09xxxxxxxxx or nothing. */
    private function mobile(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $digits = preg_replace('/^(0098|98)/', '0', $digits) ?? '';

        return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
    }

    private function base(): string
    {
        return $this->connection->livemode ? self::LIVE : self::SANDBOX;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->base())->acceptJson()->asJson()->timeout(15);
    }
}
