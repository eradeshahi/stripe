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
 * Parsian Bank (PEC, Shaparak), SOAP NewIPGServices: SalePaymentRequest for a token, GET redirect to NewIPG, the bank
 * POSTs back Token/status/RRN, then ConfirmPayment decides. An amount that differs from ours is reversed with
 * ReversalRequest. IRR only.
 */
class ParsianDriver extends AbstractGatewayDriver
{
    // PEC publishes no open sandbox: confirm TEST_BASE with the bank-issued test PIN.
    private const LIVE_BASE = 'https://pec.shaparak.ir';

    private const TEST_BASE = 'https://sandbox.pec.shaparak.ir';

    private const NS = 'https://pec.Shaparak.ir/NewIPGServices/';

    private const SERVICES = [
        'SalePaymentRequest' => ['/NewIPGServices/Sale/SaleService.asmx', 'Sale/SaleService'],
        'ConfirmPayment' => ['/NewIPGServices/Confirm/ConfirmService.asmx', 'Confirm/ConfirmService'],
        'ReversalRequest' => ['/NewIPGServices/Reverse/ReversalService.asmx', 'Reversal/ReversalService'],
    ];

    /** -1533 = already confirmed: a repeat for this token. */
    private const CONFIRMED = ['0', '-1533'];

    /** -1551 = already reversed. */
    private const REVERSED = ['0', '-102', '-1551'];

    private const CANCELED = '-138';

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'parsian',
            label: __('Parsian (PEC)'),
            credentials: [new CredentialField('pin', __('PIN (LoginAccount)'), help: __('The merchant PIN issued by Parsian E-Commerce. The bank must also whitelist this server\'s IP address.'))],
            currencies: ['irr'],
            minimumAmounts: ['irr' => 10000],
            capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify],
            description: __('Shaparak card gateway of Parsian Bank (PEC). Rial only. The customer is sent to the bank and comes back to the return URL.'),
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if ($request->currency !== 'irr' || $request->returnUrl === null) {
            return PaymentResult::failed('currency_not_supported', 'Parsian collects Iranian rials only.');
        }

        $answer = $this->call('SalePaymentRequest', [
            'LoginAccount' => $this->pin(),
            'Amount' => $request->amount,
            'OrderId' => self::orderId($request->payment),
            'CallBackUrl' => $request->returnUrl,
            'AdditionalData' => Str::limit($request->description, 100, ''),
            'Originator' => $this->mobile($request->customerPhone) ?? '',
        ]);
        $token = $answer['Token'] ?? '';

        if (($answer['Status'] ?? null) !== '0' || ! ctype_digit($token) || (int) $token < 1) {
            return PaymentResult::failed(isset($answer['Status']) ? 'parsian_'.ltrim($answer['Status'], '-') : 'gateway_error', 'The bank refused to open the payment.');
        }

        return new PaymentResult(
            PaymentStatus::RequiresAction,
            $token,
            PaymentRedirect::get($this->base().'/NewIPG/?Token='.$token),
            details: ['order_id' => (string) self::orderId($request->payment)],
        );
    }

    /** The POST-back only names the payment; ConfirmPayment decides. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $reference = (string) $payment->provider_reference;

        if (! $this->isOurs($payment, $request)) {
            return PaymentResult::pending($reference);
        }

        $status = (string) $request->input('status', $request->input('Status'));

        if ($status === self::CANCELED) {
            return PaymentResult::canceled($reference);
        }

        if ($status !== '0' || ! $this->positive($request->input('RRN'))) {
            return PaymentResult::failed('declined', 'The bank did not complete the payment.', $reference);
        }

        return $this->confirm($payment, $this->integer($request->input('Amount')))
            ?? PaymentResult::failed('verification_failed', 'The bank could not confirm the payment.', $reference);
    }

    /** Kept when the bank reports success, so a confirm that timed out is repeated by reconciliation. */
    public function returnDetails(Payment $payment, Request $request): array
    {
        if (! $this->isOurs($payment, $request) || ! $this->positive($request->input('RRN'))) {
            return [];
        }

        return array_filter([
            'rrn' => (string) $request->input('RRN'),
            'trace_no' => ctype_digit((string) $request->input('STraceNo')) ? (string) $request->input('STraceNo') : null,
            'posted_amount' => $this->integer($request->input('Amount')),
        ], fn ($value) => $value !== null);
    }

    /** Reconciliation: confirm again only a token the bank reported paid (an RRN was posted back). */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        if ($payment->provider_reference === null || ! $this->positive($payment->provider_details['rrn'] ?? null)) {
            return null;
        }

        return $this->confirm($payment, $this->integer($payment->provider_details['posted_amount'] ?? null));
    }

    /** null = the bank did not confirm the token. */
    private function confirm(Payment $payment, ?int $postedAmount): ?PaymentResult
    {
        $reference = (string) $payment->provider_reference;
        $params = ['LoginAccount' => $this->pin(), 'Token' => $reference];
        $answer = $this->call('ConfirmPayment', $params);

        if (! in_array($answer['Status'] ?? null, self::CONFIRMED, true)) {
            return null;
        }

        if ($postedAmount !== null && $postedAmount !== $payment->amount) {
            $reversed = in_array($this->call('ReversalRequest', $params)['Status'] ?? null, self::REVERSED, true);

            return PaymentResult::failed($reversed ? 'amount_mismatch' : 'amount_mismatch_not_reversed', 'The bank reported a different amount than the invoice.', $reference);
        }

        $rrn = $this->positive($answer['RRN'] ?? null) ? $answer['RRN'] : null;

        return PaymentResult::succeeded($reference, $payment->amount, 'irr', details: $rrn ? ['rrn' => $rrn] : null);
    }

    private function isOurs(Payment $payment, Request $request): bool
    {
        $order = (string) $request->input('OrderId');

        return $payment->provider_reference !== null
            && (string) $request->input('Token') === $payment->provider_reference
            && ($order === '' || $order === (string) self::orderId($payment));
    }

    /** PEC wants a numeric order id, unique per terminal: derived from the pay_ id, so a retried start is refused as a duplicate. */
    private static function orderId(Payment $payment): int
    {
        return (int) hexdec(substr(hash('sha256', $payment->id), 0, 15));
    }

    /**
     * SOAP call (document/literal, parameters wrapped in requestData); a fault or an outage throws, so the core
     * leaves the payment unchanged.
     *
     * @return array<string, string> the scalar fields of the result
     */
    private function call(string $operation, array $params): array
    {
        [$path, $service] = self::SERVICES[$operation];
        $fields = collect($params)->map(fn ($value, $name) => "<{$name}>".htmlspecialchars((string) $value, ENT_XML1).'</'.$name.'>')->implode('');
        $envelope = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            ."<{$operation} xmlns=\"".self::NS.$service."\"><requestData>{$fields}</requestData></{$operation}></soap:Body></soap:Envelope>";

        $body = Http::withBody($envelope, 'text/xml; charset=utf-8')->withHeaders(['SOAPAction' => '"'.self::NS.$service.'/'.$operation.'"'])->timeout(15)
            ->post($this->base().$path)->throw()->body();

        preg_match_all('#<(?:[\w-]+:)?(Status|Token|RRN|Message)>([^<]*)</#', $body, $matches, PREG_SET_ORDER);

        return collect($matches)->mapWithKeys(fn ($match) => [$match[1] => trim(html_entity_decode($match[2], ENT_XML1))])->all();
    }

    private function pin(): string
    {
        return (string) $this->connection->credential('pin');
    }

    private function positive(mixed $value): bool
    {
        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0;
    }

    private function integer(mixed $value): ?int
    {
        $digits = is_scalar($value) ? str_replace(',', '', (string) $value) : '';

        return ctype_digit($digits) ? (int) $digits : null;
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
