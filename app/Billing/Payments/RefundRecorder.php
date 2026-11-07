<?php

namespace App\Billing\Payments;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\EventRecorder;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;

/**
 * Records refunds that happened outside this system, identified by the external reference. No money moves here.
 * Pending and succeeded refunds both use up the refundable amount; payments.refunded_amount counts succeeded ones only.
 */
class RefundRecorder
{
    public function __construct(private readonly EventRecorder $events) {}

    /**
     * Repeating the same reference for the same payment and amount returns the original refund.
     *
     * @param  array{reference: string, amount?: ?int, status?: ?string, reason?: ?string, metadata?: ?array}  $data
     */
    public function record(Payment $payment, array $data): Refund
    {
        return DB::transaction(function () use ($payment, $data): Refund {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status !== PaymentStatus::Succeeded) {
                throw new BillingException('Only succeeded payments can be refunded.', errorCode: 'payment_not_refundable');
            }

            $refundable = $this->refundable($payment);
            $amount = $data['amount'] ?? $refundable;
            $existing = Refund::query()->where('reference', $data['reference'])->first();

            if ($existing) {
                if ($existing->payment_id === $payment->id && $existing->amount === ($data['amount'] ?? $existing->amount)) {
                    return $existing;
                }

                throw BillingException::state("The refund reference ':reference' is already in use.", replace: ['reference' => $data['reference']]);
            }

            if ($amount < 1 || $amount > $refundable) {
                throw new BillingException(
                    'Refund amount must be between 1 and the refundable amount (:refundable).',
                    param: 'amount',
                    errorCode: 'amount_too_large',
                    replace: ['refundable' => $refundable],
                );
            }

            $status = RefundStatus::tryFrom($data['status'] ?? '') ?? RefundStatus::Succeeded;

            $refund = Refund::create([
                'payment_id' => $payment->id,
                'invoice_id' => $payment->invoice_id,
                'customer_id' => $payment->customer_id,
                'amount' => $amount,
                'currency' => $payment->currency,
                'status' => $status,
                'reference' => $data['reference'],
                'reason' => $data['reason'] ?? null,
                'metadata' => $data['metadata'] ?? null,
            ]);

            if ($status === RefundStatus::Succeeded) {
                $this->markRefunded($payment, $amount);
            }

            return $refund;
        });
    }

    /** Move a pending refund to its final status as the external system reports it. */
    public function transition(Refund $refund, RefundStatus $to): Refund
    {
        return DB::transaction(function () use ($refund, $to): Refund {
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);

            if ($refund->status === $to) {
                return $refund;
            }

            if ($refund->status !== RefundStatus::Pending) {
                throw BillingException::state('A :value refund cannot change status.', replace: ['value' => $refund->status->value]);
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);
            $refund->update(['status' => $to]);

            if ($to === RefundStatus::Succeeded) {
                $this->markRefunded($payment, $refund->amount);
            }

            return $refund;
        });
    }

    public function refundable(Payment $payment): int
    {
        $held = (int) Refund::query()
            ->where('payment_id', $payment->id)
            ->whereIn('status', [RefundStatus::Pending, RefundStatus::Succeeded])
            ->sum('amount');

        return max(0, $payment->amount - $held);
    }

    private function markRefunded(Payment $payment, int $amount): void
    {
        $previous = $payment->refunded_amount;
        $payment->update(['refunded_amount' => $previous + $amount]);

        $this->events->record('payment.refunded', $payment, ['refunded_amount' => $previous]);
    }
}
