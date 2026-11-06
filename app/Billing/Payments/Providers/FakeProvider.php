<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\PaymentRedirect;
use App\Billing\Payments\Gateways\PaymentRequest;
use App\Billing\Payments\PaymentResult;
use App\Models\PaymentMethod;

/**
 * Local/test platform provider (never in production). Off-session charges succeed unless FakeProvider::$nextOutcome
 * says otherwise or the payment method token starts with tok_decline.
 */
class FakeProvider extends SignedCallbackProvider
{
    public static PaymentStatus $nextOutcome = PaymentStatus::Succeeded;

    public static function definition(): GatewayDefinition
    {
        return new GatewayDefinition('fake', 'Fake (local only)', capabilities: [GatewayCapability::Redirect, GatewayCapability::Webhook, GatewayCapability::OffSession]);
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        return PaymentResult::requiresAction(PaymentRedirect::get('https://payments.test/checkout/'.$request->payment->id), 'fake_'.$request->payment->id);
    }

    public function canChargeOffSession(?PaymentMethod $method): bool
    {
        return true;
    }

    public function chargeOffSession(PaymentRequest $request, ?PaymentMethod $method): PaymentResult
    {
        $reference = 'fake_'.$request->payment->id;

        // A token named tok_decline* is always declined, whatever nextOutcome says.
        return self::$nextOutcome === PaymentStatus::Succeeded && ! str_starts_with((string) $method?->provider_reference, 'tok_decline')
            ? new PaymentResult(PaymentStatus::Succeeded, reference: $reference)
            : PaymentResult::failed('card_declined', 'The fake provider declined the charge.', $reference);
    }
}
