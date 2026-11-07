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

/**
 * Bank Mellat (Behpardakht, Shaparak), SOAP: bpPayRequest, POST form to startpay with the RefId, the bank POSTs back
 * RefId/ResCode/SaleOrderId/SaleReferenceId, then bpVerifyRequest and bpSettleRequest decide. A failed settle or an
 * amount that differs from ours is reversed with bpReversalRequest. IRR only.
 */
class MellatDriver extends AbstractGatewayDriver
{
    // Behpardakht publishes no open sandbox: confirm TEST_BASE with the bank-issued test terminal.
    private const LIVE_BASE = 'https://bpm.shaparak.ir';

    private const TEST_BASE = 'https://sandbox.bpm.shaparak.ir';

    private const SERVICE = '/pgwchannel/services/pgw';

    private const NS = 'http://interfaces.core.sw.bps.com/';

    /** 43 = already verified, 45 = already settled: a repeat for the same order and sale reference. */
    private const VERIFIED = ['0', '43'];

    private const SETTLED = ['0', '45'];

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'mellat',
            label: __('Mellat (Behpardakht)'),
            credentials: [
                new CredentialField('terminal_id', __('Terminal ID'), help: __('The terminal number issued by Behpardakht Mellat. The bank must also whitelist this server\'s IP address.')),
                new CredentialField('username', __('Username')),
                new CredentialField('password', __('Password')),
            ],
            currencies: ['irr'],
            minimumAmounts: ['irr' => 10000],
            capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify],
            description: __('Shaparak card gateway of Bank Mellat (Behpardakht). Rial only. The customer is sent to the bank with a POST form and comes back to the return URL.'),
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if ($request->currency !== 'irr' || $request->returnUrl === null) {
            return PaymentResult::failed('currency_not_supported', 'Mellat collects Iranian rials only.');
        }

        $now = now('Asia/Tehran');
        $answer = $this->call('bpPayRequest', $this->auth() + [
            'orderId' => self::orderId($request->payment),
            'amount' => $request->amount,
            'localDate' => $now->format('Ymd'),
            'localTime' => $now->format('His'),
            'additionalData' => Str::limit((string) $request->description, 100, ''),
            'callBackUrl' => $request->returnUrl,
            'payerId' => 0,
        ]);

        [$code, $refId] = array_pad(explode(',', (string) $answer, 2), 2, '');

        if ($code !== '0' || ! preg_match('/^[A-Za-z0-9]{1,64}$/', $refId)) {
            return PaymentResult::failed($code === '' ? 'gateway_error' : 'mellat_'.$code, 'The bank refused to open the payment.');
        }

        return new PaymentResult(
            PaymentStatus::RequiresAction,
            $refId,
            PaymentRedirect::post($this->base().'/pgwchannel/startpay.mellat', ['RefId' => $refId]),
            details: ['order_id' => (string) self::orderId($request->payment)],
        );
    }

    /** The POST-back only names the payment; verify and settle decide. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $reference = (string) $payment->provider_reference;

        if (! $this->isOurs($payment, $request)) {
            return PaymentResult::pending($reference);
        }

        $resCode = (string) $request->input('ResCode');

        if ($resCode === '17') {
            return PaymentResult::canceled($reference);
        }

        $saleReference = (string) $request->input('SaleReferenceId');

        if ($resCode !== '0' || ! ctype_digit($saleReference)) {
            return PaymentResult::failed('declined', 'The bank did not complete the payment.', $reference);
        }

        return $this->complete($payment, $saleReference, $this->integer($request->input('FinalAmount')))
            ?? PaymentResult::failed('verification_failed', 'The bank could not verify the payment.', $reference);
    }

    /** The sale reference (and the amount the bank posted), kept so a verify that timed out is repeated by reconciliation. */
    public function returnDetails(Payment $payment, Request $request): array
    {
        if (! $this->isOurs($payment, $request) || ! ctype_digit((string) $request->input('SaleReferenceId'))) {
            return [];
        }

        return array_filter([
            'sale_reference_id' => (string) $request->input('SaleReferenceId'),
            'posted_amount' => $this->integer($request->input('FinalAmount')),
        ], fn ($value) => $value !== null);
    }

    /** Reconciliation: verify and settle again with the sale reference the bank posted back; without one nothing is asked. */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        $saleReference = $payment->provider_details['sale_reference_id'] ?? null;

        if ($payment->provider_reference === null || ! is_string($saleReference) || ! ctype_digit($saleReference)) {
            return null;
        }

        return $this->complete($payment, $saleReference, $this->integer($payment->provider_details['posted_amount'] ?? null));
    }

    /** null = the bank did not verify the sale. */
    private function complete(Payment $payment, string $saleReference, ?int $postedAmount): ?PaymentResult
    {
        $reference = (string) $payment->provider_reference;
        $order = self::orderId($payment);
        $params = $this->auth() + ['orderId' => $order, 'saleOrderId' => $order, 'saleReferenceId' => $saleReference];

        if (! in_array($this->call('bpVerifyRequest', $params), self::VERIFIED, true)) {
            return null;
        }

        if ($postedAmount !== null && $postedAmount !== $payment->amount) {
            return PaymentResult::failed($this->reverse($params) ? 'amount_mismatch' : 'amount_mismatch_not_reversed', 'The bank reported a different amount than the invoice.', $reference);
        }

        if (! in_array($this->call('bpSettleRequest', $params), self::SETTLED, true)) {
            return PaymentResult::failed($this->reverse($params) ? 'settle_failed' : 'settle_failed_not_reversed', 'The bank could not settle the payment.', $reference);
        }

        return PaymentResult::succeeded($reference, $payment->amount, 'irr', details: ['sale_reference_id' => $saleReference]);
    }

    private function reverse(array $params): bool
    {
        return $this->call('bpReversalRequest', $params) === '0';
    }

    private function isOurs(Payment $payment, Request $request): bool
    {
        $saleOrder = (string) $request->input('SaleOrderId');

        return $payment->provider_reference !== null
            && (string) $request->input('RefId') === $payment->provider_reference
            && ($saleOrder === '' || $saleOrder === (string) self::orderId($payment));
    }

    /** Mellat wants a numeric order id, unique per terminal: derived from the pay_ id, so a retried start is refused as a duplicate. */
    private static function orderId(Payment $payment): int
    {
        return (int) hexdec(substr(hash('sha256', $payment->id), 0, 15));
    }

    /** @return array{terminalId: string, userName: string, userPassword: string} */
    private function auth(): array
    {
        return [
            'terminalId' => (string) $this->connection->credential('terminal_id'),
            'userName' => (string) $this->connection->credential('username'),
            'userPassword' => (string) $this->connection->credential('password'),
        ];
    }

    /** SOAP call; a fault or an outage throws, so the core leaves the payment unchanged. */
    private function call(string $method, array $params): ?string
    {
        $fields = collect($params)->map(fn ($value, $name) => "<{$name}>".htmlspecialchars((string) $value, ENT_XML1).'</'.$name.'>')->implode('');
        $envelope = '<?xml version="1.0" encoding="utf-8"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns1="'.self::NS.'">'
            ."<soapenv:Body><ns1:{$method}>{$fields}</ns1:{$method}></soapenv:Body></soapenv:Envelope>";

        $body = Http::withBody($envelope, 'text/xml; charset=utf-8')->withHeaders(['SOAPAction' => '""'])->timeout(15)
            ->post($this->base().self::SERVICE)->throw()->body();

        return preg_match('#<(?:[\w-]+:)?return>([^<]*)</(?:[\w-]+:)?return>#', $body, $match) ? trim(html_entity_decode($match[1], ENT_XML1)) : null;
    }

    private function integer(mixed $value): ?int
    {
        $digits = is_scalar($value) ? str_replace(',', '', (string) $value) : '';

        return ctype_digit($digits) ? (int) $digits : null;
    }

    private function base(): string
    {
        return $this->connection->livemode ? self::LIVE_BASE : self::TEST_BASE;
    }
}
