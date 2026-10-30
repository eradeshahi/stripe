<?php

namespace App\Billing\Payments\Providers;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\PaymentProvider;
use App\Billing\Payments\PaymentResult;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * Local/test driver. Off-session charges succeed unless FakeProvider::$nextOutcome says otherwise.
 */
class FakeProvider implements PaymentProvider
{
    public static PaymentStatus $nextOutcome = PaymentStatus::Succeeded;

    public function name(): string
    {
        return 'fake';
    }

    public function createPayment(Payment $payment, Invoice $invoice, array $options = []): PaymentResult
    {
        return new PaymentResult(
            PaymentStatus::RequiresAction,
            reference: 'fake_'.$payment->id,
            redirectUrl: 'https://payments.test/checkout/'.$payment->id,
        );
    }

    public function chargeOffSession(Payment $payment, Invoice $invoice): PaymentResult
    {
        return self::$nextOutcome === PaymentStatus::Succeeded
            ? new PaymentResult(PaymentStatus::Succeeded, reference: 'fake_'.$payment->id)
            : PaymentResult::failed('card_declined', 'The fake provider declined the charge.', 'fake_'.$payment->id);
    }

    public function parseWebhook(Request $request): PaymentResult
    {
        return new PaymentResult(
            PaymentStatus::from((string) $request->json('status')),
            reference: $request->json('reference'),
            paymentId: $request->json('payment_id'),
        );
    }
}
