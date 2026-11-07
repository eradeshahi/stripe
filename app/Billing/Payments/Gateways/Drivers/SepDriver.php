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
 * Saman Electronic Payment (SEP, Shaparak). Token request, POST-form redirect, the bank POSTs the customer back to
 * our return URL, and the outcome is decided only by the server-side VerifyTransaction call. A verified amount that
 * differs from ours is reversed at once. IRR only. Other Shaparak banks follow the same shape (docs/features/payment-gateways.md).
 */
class SepDriver extends AbstractGatewayDriver
{
    // SEP publishes no open sandbox: confirm TEST_BASE with the bank-issued test terminal.
    private const LIVE_BASE = 'https://sep.shaparak.ir';

    private const TEST_BASE = 'https://sandbox.sep.shaparak.ir';

    private const VERIFY_PATH = '/verifyTxnRandomSessionkey/ipg';

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: 'sep',
            label: 'Saman Electronic Payment (SEP)',
            credentials: [new CredentialField('terminal_id', 'Terminal ID', help: 'The terminal (merchant) number issued by Saman Bank. The bank must also whitelist this server\'s IP address.')],
            currencies: ['irr'],
            minimumAmounts: ['irr' => 10000],
            capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify],
            description: 'Shaparak card gateway of Saman Bank. Rial only. The customer is sent to the bank with a POST form and comes back to the return URL.',
        );
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if ($request->currency !== 'irr' || $request->returnUrl === null) {
            return PaymentResult::failed('currency_not_supported', 'SEP collects Iranian rials only.');
        }

        $body = array_filter([
            'action' => 'token',
            'TerminalId' => $this->terminal(),
            'Amount' => $request->amount,
            'ResNum' => $request->payment->id,
            'RedirectUrl' => $request->returnUrl,
            'CellNumber' => $this->mobile($request->customerPhone),
        ], fn ($value) => $value !== null);

        $json = $this->http()->post('/onlinepg/onlinepg', $body)->json();

        if (($json['status'] ?? null) !== 1 || ! is_string($json['token'] ?? null) || $json['token'] === '') {
            return PaymentResult::failed('gateway_error', 'The bank refused to open the payment.');
        }

        return PaymentResult::requiresAction(PaymentRedirect::post($this->base().'/OnlinePG/OnlinePG', ['Token' => $json['token']]), $json['token']);
    }

    /** The bank's POST-back only says which payment came back; VerifyTransaction decides. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $reference = $payment->provider_reference;
        $resNum = (string) $request->input('ResNum', $payment->id);

        if ($reference === null || $resNum !== $payment->id) {
            return PaymentResult::pending((string) $reference);
        }

        $state = (string) $request->input('State');

        if ($state === 'CanceledByUser' || (string) $request->input('Status') === '1') {
            return PaymentResult::canceled($reference);
        }

        $refNum = (string) $request->input('RefNum');

        if ($state !== 'OK' || $refNum === '') {
            return PaymentResult::failed('declined', 'The bank did not complete the payment.', $reference);
        }

        return $this->verify($payment, $reference, $refNum)
            ?? PaymentResult::failed('verification_failed', 'The bank could not verify the payment.', $reference);
    }

    /** The bank's reference numbers, kept so a verify that timed out can be repeated and the bank statement matched. */
    public function returnDetails(Payment $payment, Request $request): array
    {
        if ((string) $request->input('ResNum', $payment->id) !== $payment->id) {
            return [];
        }

        $details = [];

        foreach (['ref_num' => 'RefNum', 'trace_no' => 'TraceNo', 'rrn' => 'Rrn'] as $key => $field) {
            $value = $request->input($field);

            if (is_scalar($value) && preg_match('/^[A-Za-z0-9_\-]{1,100}$/', (string) $value)) {
                $details[$key] = (string) $value;
            }
        }

        return $details;
    }

    /** Reconciliation: VerifyTransaction with the RefNum the bank posted back; without one the bank reverses the payment itself. */
    public function lookupPayment(Payment $payment): ?PaymentResult
    {
        $refNum = $payment->provider_details['ref_num'] ?? null;

        if ($payment->provider_reference === null || ! is_string($refNum) || $refNum === '') {
            return null;
        }

        return $this->verify($payment, $payment->provider_reference, $refNum);
    }

    /**
     * Code 2 (already verified) decides nothing: SEP does not say for which order, so a RefNum replayed from another
     * payment must not settle this one. null = not verified (any other code).
     */
    private function verify(Payment $payment, string $reference, string $refNum): ?PaymentResult
    {
        $verify = $this->call('VerifyTransaction', $refNum);
        $info = (array) ($verify['VerifyInfo'] ?? []);

        if (($verify['ResultCode'] ?? null) === 2) {
            return PaymentResult::pending($reference);
        }

        if (($verify['ResultCode'] ?? null) !== 0 || ($verify['Success'] ?? false) !== true) {
            return null;
        }

        $paid = $this->integer($info['OrginalAmount'] ?? null);

        if ($paid !== $payment->amount) {
            $reversed = ($this->call('ReverseTransaction', $refNum)['ResultCode'] ?? null) === 0;

            return PaymentResult::failed($reversed ? 'amount_mismatch' : 'amount_mismatch_not_reversed', 'The bank reported a different amount than the invoice.', $reference);
        }

        $details = array_filter([
            'trace_no' => is_scalar($info['StraceNo'] ?? null) ? (string) $info['StraceNo'] : null,
            'rrn' => is_scalar($info['RRN'] ?? null) ? (string) $info['RRN'] : null,
        ], fn ($value) => $value !== null && $value !== '');

        return PaymentResult::succeeded($reference, $paid, 'irr', details: $details ?: null);
    }

    /** @return array<string, mixed> */
    private function call(string $action, string $refNum): array
    {
        return $this->http()->post(self::VERIFY_PATH.'/'.$action, ['RefNum' => $refNum, 'TerminalNumber' => $this->terminal()])->throw()->json() ?? [];
    }

    private function integer(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private function terminal(): int|string
    {
        $id = (string) $this->connection->credential('terminal_id');

        return ctype_digit($id) ? (int) $id : $id;
    }

    /** SEP wants an Iranian mobile number as 09xxxxxxxxx. */
    private function mobile(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $digits = preg_replace('/^(0098|98)/', '0', $digits);

        return preg_match('/^09\d{9}$/', $digits) ? $digits : null;
    }

    private function base(): string
    {
        return $this->connection->livemode ? self::LIVE_BASE : self::TEST_BASE;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->base())->acceptJson()->asJson()->timeout(15);
    }
}
