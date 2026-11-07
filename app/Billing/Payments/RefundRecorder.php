<?php

namespace App\Billing\Payments;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\EventRecorder;
use App\Models\InvoicePayment;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;

/**
 * Records refunds that happened outside this system, identified by the external reference. No money moves here.
 * Pending and succeeded refunds both use up the refundable amount; payments.refunded_amount counts succeeded ones only.
 * Refundable is what the gateway holds: a succeeded payment, or the reported amount of an unkept mismatch, in the
 * currency it was collected in. A payment flagged requires_refund_at loses the flag once that is fully refunded.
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

            if (! $payment->isRefundable()) {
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
                'currency' => $payment->collectedCurrency(),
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
        return $this->change($refund, $to, reversal: false);
    }

    /**
     * The gateway reports that a refund it had completed failed or was canceled after all: the money is back with
     * the merchant, so the refund stops counting (refunded_amount, refundable amount) and the payment is flagged
     * again if billing never kept that money. Repeats are no-ops.
     */
    public function reverse(Refund $refund, RefundStatus $to): Refund
    {
        return $this->change($refund, $to, reversal: true);
    }

    private function change(Refund $refund, RefundStatus $to, bool $reversal): Refund
    {
        return DB::transaction(function () use ($refund, $to, $reversal): Refund {
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            $from = $refund->status;

            if ($from === $to) {
                return $refund;
            }

            $reverses = $reversal && $from === RefundStatus::Succeeded && ! $to->holdsAmount();

            if ($from !== RefundStatus::Pending && ! $reverses) {
                throw BillingException::state('A :value refund cannot change status.', replace: ['value' => $from->value]);
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($refund->payment_id);
            $refund->update(['status' => $to]);

            if ($to === RefundStatus::Succeeded) {
                $this->markRefunded($payment, $refund->amount);
            }

            if ($reverses) {
                $payment->update(['refunded_amount' => max(0, $payment->refunded_amount - $refund->amount)]);
                $this->flagIfUnkept($payment);
            }

            $this->events->record('refund.updated', $refund, ['status' => $from->value]);
            $to === RefundStatus::Failed && $this->events->record('refund.failed', $refund);

            return $refund;
        });
    }

    public function refundable(Payment $payment): int
    {
        $held = (int) Refund::query()
            ->where('payment_id', $payment->id)
            ->whereIn('status', [RefundStatus::Pending, RefundStatus::Succeeded])
            ->sum('amount');

        return max(0, $payment->collectedAmount() - $held);
    }

    private function markRefunded(Payment $payment, int $amount): void
    {
        $previous = $payment->refunded_amount;
        $flagged = $payment->requires_refund_at;
        $cleared = $flagged !== null && $previous + $amount >= $payment->collectedAmount();
        $payment->update(['refunded_amount' => $previous + $amount] + ($cleared ? ['requires_refund_at' => null] : []));

        $this->events->record('payment.refunded', $payment, ['refunded_amount' => $previous] + ($cleared ? ['requires_refund_at' => $flagged->getTimestamp()] : []));
    }

    /** Money billing never kept: an unkept mismatch, or a succeeded payment that paid no invoice (payment.requires_refund). */
    private function flagIfUnkept(Payment $payment): void
    {
        // markPaid also counts a payment whose reference was already reported on its invoice (no payment_id on that row).
        $unkept = $payment->isUnkeptMismatch()
            || ($payment->status === PaymentStatus::Succeeded && ! InvoicePayment::query()
                ->where(fn ($q) => $q->where('payment_id', $payment->id)
                    ->orWhere(fn ($q) => $q->where('invoice_id', $payment->invoice_id)->where('reference', $payment->provider_reference ?? $payment->id)))
                ->exists());

        if ($payment->requires_refund_at === null && $unkept && $payment->refunded_amount < $payment->collectedAmount()) {
            $payment->update(['requires_refund_at' => now()]);
            $this->events->record('payment.requires_refund', $payment);
        }
    }
}
