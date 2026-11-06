<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\PaymentResult;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;

/**
 * Local/test driver. Off-session charges succeed unless FakeProvider::$nextOutcome says otherwise
 * or the payment method token starts with tok_decline.
 */
class FakeProvider extends SignedCallbackProvider
{
    public static PaymentStatus $nextOutcome = PaymentStatus::Succeeded;

    public function name(): string
    {
        return 'fake';
    }

    public function supportsOffSession(): bool
    {
        return true;
    }

    public function createPayment(Payment $payment, Invoice $invoice, array $options = []): PaymentResult
    {
        return new PaymentResult(
            PaymentStatus::RequiresAction,
            reference: 'fake_'.$payment->id,
            redirectUrl: 'https://payments.test/checkout/'.$payment->id,
        );
    }

    public function chargeOffSession(Payment $payment, Invoice $invoice, ?PaymentMethod $method = null): PaymentResult
    {
        // A token named tok_decline* is always declined, whatever nextOutcome says.
        return self::$nextOutcome === PaymentStatus::Succeeded && ! str_starts_with((string) $method?->provider_reference, 'tok_decline')
            ? new PaymentResult(PaymentStatus::Succeeded, reference: 'fake_'.$payment->id)
            : PaymentResult::failed('card_declined', 'The fake provider declined the charge.', 'fake_'.$payment->id);
    }
}
