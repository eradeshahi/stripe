<?php

namespace App\Billing\Payments\Gateways\Drivers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\Gateways\CredentialField;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\PaymentResult;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Bank Pasargad (PEP, Shaparak), REST API "dorsa1": getToken, invoice-based purchase, redirect to the bank's url, the
 * customer comes back with the invoice id, then confirm-transactions decides and reports the amount. An amount that
 * differs from ours is reversed with reverse-transactions. IRR only.
 */
class PasargadDriver extends AbstractGatewayDriver
{
    // PEP publishes no open sandbox: confirm TEST_BASE with the bank-issued test terminal.
    private const LIVE_BASE = 'https://pep.shaparak.ir/dorsa1';

    private const TEST_BASE = 'https://sandbox.pep.shaparak.ir/dorsa1';

    /** confirm-transactions: 13029 = already confirmed. payment-inquiry: data.status 0 = paid. */
    private const ALREADY_CONFIRMED = 13029;

    private ?string $token = null;

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'pasargad',
            label: __('Pasargad (PEP)'),
            credentials: [
                new CredentialField('terminal_number', __('Terminal number'), help: __('The terminal number issued by Pasargad Electronic Payment.')),
                new CredentialField('username', __('Username')),
                new CredentialField('password', __('Password')),
            ],
            currencies: ['irr'],
            minimumAmounts: ['irr' => 10000],
            capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify],
            description: __('Shaparak card gateway of Bank Pasargad (PEP). Rial only. The customer is sent to the bank and comes back to the return URL.'),
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if ($request->currency !== 'irr' || $request->returnUrl === null) {
            return PaymentResult::failed('currency_not_supported', 'Pasargad collects Iranian rials only.');
        }

        $json = $this->call('/api/payment/purchase', array_filter([
            'invoice' => self::invoiceId($request->payment),
            'invoiceDate' => now('Asia/Tehran')->format('Y/m/d H:i:s'),
            'amount' => $request->amount,
            'callbackApi' => $request->returnUrl,
            'description' => Str::limit($request->description, 100, ''),
            'mobileNumber' => $this->mobile($request->customerPhone),
            'payerMail' => filter_var($request->customerEmail, FILTER_VALIDATE_EMAIL) ?: null,
            'serviceCode' => 8,
            'serviceType' => 'PURCHASE',
            'terminalNumber' => $this->terminal(),
        ], fn ($value) => $value !== null));

        $urlId = $json['data']['urlId'] ?? null;
        $url = $json['data']['url'] ?? null;

        if (($json['resultCode'] ?? null) !== 0 || ! is_string($urlId) || $urlId === '' || ! is_string($url) || ! $this->onBankHost($url)) {
            $code = $json['resultCode'] ?? null;

            return PaymentResult::failed(is_int($code) && $code !== 0 ? 'pasargad_'.$code : 'gateway_error', 'The bank refused to open the payment.');
        }

        return new PaymentResult(PaymentStatus::RequiresAction, $urlId, PaymentRedirect::get($url), details: ['order_id' => self::invoiceId($request->payment)]);
    }

    /**
     * The return only names the invoice; confirm-transactions decides. A confirm that fails after a non-success
     * status means the customer gave up.
     */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $reference = (string) $payment->provider_reference;

        if ($payment->provider_reference === null || (string) $request->input('invoiceId') !== self::invoiceId($payment)) {
            return PaymentResult::pending($reference);
        }

        $result = $this->confirm($payment);

        if ($result !== null) {
            return $result;
        }

        return strtolower((string) $request->input('status', 'success')) === 'success'
            ? PaymentResult::failed('verification_failed', 'The bank could not confirm the payment.', $reference)
            : PaymentResult::canceled($reference);
    }

    /** Reconciliation: confirm only an invoice the inquiry reports paid. */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        if ($payment->provider_reference === null || ($this->inquiry($payment)['status'] ?? null) !== 0) {
            return null;
        }

        return $this->confirm($payment);
    }

    /** null = not confirmed. */
    private function confirm(Payment $payment): ?PaymentResult
    {
        $reference = (string) $payment->provider_reference;
        $params = ['invoice' => self::invoiceId($payment), 'urlId' => $reference];
        $json = $this->call('/api/payment/confirm-transactions', $params);
        $data = (array) ($json['data'] ?? []);

        $paid = match ($json['resultCode'] ?? null) {
            0 => $this->integer($data['amount'] ?? null),
            self::ALREADY_CONFIRMED => $this->paidAmount($this->inquiry($payment)),
            default => null,
        };

        if ($paid === null) {
            return null;
        }

        if ($paid !== $payment->amount) {
            $reversed = ($this->call('/api/payment/reverse-transactions', $params)['resultCode'] ?? null) === 0;

            return PaymentResult::failed($reversed ? 'amount_mismatch' : 'amount_mismatch_not_reversed', 'The bank reported a different amount than the invoice.', $reference);
        }

        $details = array_filter([
            'reference_number' => is_scalar($data['referenceNumber'] ?? null) ? (string) $data['referenceNumber'] : null,
            'track_id' => is_scalar($data['trackId'] ?? null) ? (string) $data['trackId'] : null,
        ], fn ($value) => $value !== null && $value !== '');

        return PaymentResult::succeeded($reference, $paid, 'irr', details: $details ?: null);
    }

    /** @return array<string, mixed> */
    private function inquiry(Payment $payment): array
    {
        return (array) ($this->call('/api/payment/payment-inquiry', ['invoiceId' => self::invoiceId($payment)])['data'] ?? []);
    }

    private function paidAmount(array $inquiry): ?int
    {
        return ($inquiry['status'] ?? null) === 0 ? $this->integer($inquiry['amount'] ?? null) : null;
    }

    /** PEP's invoice number, unique per terminal: derived from the pay_ id, so a retried start is refused as a duplicate. */
    private static function invoiceId(Payment $payment): string
    {
        return (string) hexdec(substr(hash('sha256', $payment->id), 0, 15));
    }

    /**
     * Gateway answers (even 4xx carrying a resultCode) are data; outages throw so the core reports them.
     *
     * @return array<string, mixed>
     */
    private function call(string $path, array $payload): array
    {
        $response = Http::baseUrl($this->base())->acceptJson()->asJson()->timeout(15)->withToken($this->token())->post($path, $payload);

        if ($response->serverError()) {
            $response->throw();
        }

        return $response->json() ?? [];
    }

    /** Bearer token for the calls of this request (PEP tokens are short-lived). */
    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $json = Http::baseUrl($this->base())->acceptJson()->asJson()->timeout(15)->post('/token/getToken', [
            'username' => (string) $this->connection->credential('username'),
            'password' => (string) $this->connection->credential('password'),
        ])->throw()->json();

        if (($json['resultCode'] ?? null) !== 0 || ! is_string($json['token'] ?? null) || $json['token'] === '') {
            throw new RuntimeException('Pasargad refused the credentials.');
        }

        return $this->token = $json['token'];
    }

    private function onBankHost(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && strtolower((string) parse_url($url, PHP_URL_HOST)) === parse_url($this->base(), PHP_URL_HOST);
    }

    private function terminal(): int|string
    {
        $number = (string) $this->connection->credential('terminal_number');

        return ctype_digit($number) ? (int) $number : $number;
    }

    private function integer(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private function mobile(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $digits = preg_replace('/^(0098|98)/', '0', $digits) ?? '';

        return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
    }

    private function base(): string
    {
        return $this->connection->livemode ? self::LIVE_BASE : self::TEST_BASE;
    }
}
