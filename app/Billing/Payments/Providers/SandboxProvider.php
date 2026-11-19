<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Payments\Gateways\AbstractGatewayDriver;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\Gateways\RefundResult;
use App\Billing\Payments\PaymentResult;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;

/**
 * The sandbox payment simulator: test mode only, no network call ever. The customer is sent to our own simulated
 * checkout (/sandbox/pay/{token}) and the test card they enter decides the outcome, as with Stripe's test cards.
 * It serves the platform fallback in test mode and every test-mode connection of a gateway without a sandbox.
 */
final class SandboxProvider extends AbstractGatewayDriver
{
    public const KEY = 'sandbox';

    public const TOKEN_PREFIX = 'sbx_card_';

    public const SUCCESS = '4242424242424242';

    /**
     * Test cards: null = approved; [code, message] = declined; 'later' entries approve a customer-present payment
     * and decline every later automatic charge (renewals, dunning).
     *
     * @var array<string, array{0: ?array{0: string, 1: string}, 1: ?array{0: string, 1: string}}>
     */
    public const CARDS = [
        '4242424242424242' => [null, null],
        '5555555555554444' => [null, null],
        '4000000000000002' => [['card_declined', 'The card was declined.'], ['card_declined', 'The card was declined.']],
        '4000000000009995' => [['insufficient_funds', 'The card has insufficient funds.'], ['insufficient_funds', 'The card has insufficient funds.']],
        '4000000000000069' => [['expired_card', 'The card has expired.'], ['expired_card', 'The card has expired.']],
        '4000000000000127' => [['incorrect_cvc', 'The card security code is incorrect.'], ['incorrect_cvc', 'The card security code is incorrect.']],
        '4000000000000341' => [null, ['card_declined', 'The card was declined.']],
        '4000002500003155' => [null, ['authentication_required', 'The card needs the customer to authenticate the payment.']],
    ];

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition(
            key: self::KEY,
            label: 'Sandbox (simulated payments)',
            capabilities: [GatewayCapability::Redirect, GatewayCapability::ReturnVerify, GatewayCapability::OffSession, GatewayCapability::Refunds],
            description: 'Test mode only. Payments are approved or declined by test card numbers; no gateway is contacted and no money moves.',
            sandbox: true,
        );
    }

    /** Whether test-mode connections of this gateway are served by the simulator instead of the gateway. */
    public static function simulates(GatewayDefinition $definition): bool
    {
        return ! $definition->sandbox && ! in_array($definition->key, (array) config('billing.sandbox.real_gateways', []), true);
    }

    public static function isTestCard(string $number): bool
    {
        return isset(self::CARDS[$number]);
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $this->assertTestMode();
        $token = $request->payment->return_token ?? throw new LogicException('A sandbox payment needs a return token.');

        return PaymentResult::requiresAction(PaymentRedirect::get(url('/sandbox/pay/'.$token)), $this->reference($request->payment));
    }

    /** The simulated checkout stored what the tester chose; nothing here comes from the browser. */
    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $this->assertTestMode();
        $choice = (array) ($payment->provider_details['sandbox'] ?? []);
        $reference = $this->reference($payment);
        $card = (string) ($choice['card'] ?? '');

        if (($choice['action'] ?? null) === 'cancel') {
            return PaymentResult::canceled($reference);
        }

        if (($choice['action'] ?? null) !== 'pay' || ! self::isTestCard($card)) {
            return PaymentResult::pending($reference);
        }

        if ($decline = self::CARDS[$card][0]) {
            return PaymentResult::failed($decline[0], $decline[1], $reference);
        }

        return PaymentResult::succeeded($reference, $payment->amount, $payment->currency,
            paymentMethod: $this->connection->isPlatform() ? self::paymentMethod($card) : null);
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return ! $this->connection->livemode && str_starts_with((string) $method?->provider_reference, self::TOKEN_PREFIX);
    }

    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        $this->assertTestMode();
        $card = Str::after((string) $method?->provider_reference, self::TOKEN_PREFIX);
        $reference = $this->reference($request->payment);

        if (! self::isTestCard($card)) {
            return PaymentResult::failed('card_declined', 'Not a sandbox test card.', $reference);
        }

        $decline = self::CARDS[$card][1];

        return $decline
            ? PaymentResult::failed($decline[0], $decline[1], $reference)
            : PaymentResult::succeeded($reference, $request->amount, $request->currency);
    }

    public function refund(Payment $payment, int $amount, ?string $reason = null): RefundResult
    {
        $this->assertTestMode();

        return RefundResult::succeeded('sbx_re_'.Str::lower(Str::random(20)));
    }

    /** @return array<string, mixed> */
    public static function paymentMethod(string $card): array
    {
        return [
            'type' => 'card',
            'token' => self::TOKEN_PREFIX.$card,
            'card' => ['brand' => str_starts_with($card, '5') ? 'mastercard' : 'visa', 'last4' => substr($card, -4), 'exp_month' => 12, 'exp_year' => (int) now()->addYears(3)->format('Y')],
        ];
    }

    private function reference(Payment $payment): string
    {
        return 'sbx_'.$payment->id;
    }

    private function assertTestMode(): void
    {
        if ($this->connection->livemode) {
            throw new LogicException('The sandbox simulator never takes live-mode payments.');
        }
    }
}
