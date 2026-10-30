<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\PaymentManager;
use App\Billing\Payments\PaymentResult;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(
        private readonly PaymentManager $providers,
        private readonly InvoiceService $invoices,
        private readonly DunningService $dunning,
        private readonly EventRecorder $events,
    ) {}

    /**
     * Customer-present payment: returns the payment with a redirect_url to send the customer to.
     *
     * @param  array{return_url?: string}  $options
     */
    public function start(Invoice $invoice, ?string $provider = null, array $options = []): Payment
    {
        $payment = $this->newPayment($invoice, $provider);

        return $this->apply($payment, $this->providers->driver($payment->provider)->createPayment($payment, $invoice, $options));
    }

    /**
     * Customer-absent payment for charge_automatically invoices (renewals and dunning retries).
     */
    public function collectOffSession(Invoice $invoice): Payment
    {
        $payment = $this->newPayment($invoice, null);

        return $this->apply($payment, $this->providers->driver($payment->provider)->chargeOffSession($payment, $invoice));
    }

    public function handleWebhook(string $provider, Request $request): Payment
    {
        $result = $this->providers->driver($provider)->parseWebhook($request);

        $payment = Payment::query()
            ->where('provider', $provider)
            ->where(fn ($q) => $q
                ->where('id', $result->paymentId)
                ->when($result->reference, fn ($q) => $q->orWhere('provider_reference', $result->reference)))
            ->first();

        if (! $payment) {
            throw new BillingException('No such payment.', status: 404);
        }

        return $this->apply($payment, $result);
    }

    /**
     * Idempotent: once a payment reached a final status, later results for it are ignored.
     */
    private function apply(Payment $payment, PaymentResult $result): Payment
    {
        return DB::transaction(function () use ($payment, $result): Payment {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status->isFinal()) {
                return $payment;
            }

            $payment->update([
                'status' => $result->status,
                'provider_reference' => $result->reference ?? $payment->provider_reference,
                'redirect_url' => $result->redirectUrl ?? $payment->redirect_url,
                'failure_code' => $result->failureCode,
                'failure_message' => $result->failureMessage,
            ]);

            $this->events->record("payment.{$result->status->value}", $payment);

            $invoice = $payment->invoice;

            if ($result->status === PaymentStatus::Succeeded) {
                if (in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
                    $this->invoices->markPaid($invoice, $payment);
                } else {
                    // Money arrived for an invoice that is already paid or void: needs a refund by a human.
                    $this->events->record('payment.requires_refund', $payment);
                }
            }

            if ($result->status === PaymentStatus::Failed && $invoice->isOpen()) {
                $this->dunning->paymentFailed($invoice);
            }

            return $payment;
        });
    }

    private function newPayment(Invoice $invoice, ?string $provider): Payment
    {
        if (! $invoice->isOpen() || $invoice->amount_remaining <= 0) {
            throw BillingException::state('Only open invoices with an amount remaining can be paid.');
        }

        return Payment::create([
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'provider' => $provider ?? $this->providers->getDefaultDriver(),
            'amount' => $invoice->amount_remaining,
            'currency' => $invoice->currency,
            'status' => PaymentStatus::Pending,
        ]);
    }
}
