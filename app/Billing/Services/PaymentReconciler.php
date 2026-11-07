<?php

namespace App\Billing\Services;

use App\Billing\Enums\PaymentStatus;
use App\Models\Payment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * billing:payments:reconcile. Re-checks connection payments that are still open on our side (a verify that timed
 * out, a customer who never came back) with the gateway, and cancels the ones still unresolved after the cut-off.
 * Platform-provider payments are not touched; one payment's failure is reported and the run continues.
 */
class PaymentReconciler
{
    /** Never ask about one payment more often than this; older payments are asked less often (a quarter of their age). */
    private const MIN_INTERVAL_SECONDS = 540;

    public function __construct(private readonly PaymentService $payments) {}

    /** @return array{checked: int, settled: int, abandoned: int, errors: int} */
    public function run(): array
    {
        $stats = ['checked' => 0, 'settled' => 0, 'abandoned' => 0, 'errors' => 0];
        $now = now();
        $minAge = $now->copy()->subMinutes((int) config('billing.payments.reconcile.min_age_minutes', 5));
        $cutoff = $now->copy()->subHours((int) config('billing.payments.reconcile.cutoff_hours', 48));

        $this->open()
            ->whereNotNull('provider_reference')
            ->where('created_at', '<=', $minAge)
            ->where('created_at', '>', $cutoff)
            ->where(fn (Builder $q) => $q->whereNull('reconciled_at')->orWhere('reconciled_at', '<=', $now->copy()->subSeconds(self::MIN_INTERVAL_SECONDS)))
            ->chunkById(100, function ($chunk) use (&$stats, $now): void {
                foreach ($chunk as $payment) {
                    if (! $this->due($payment, $now)) {
                        continue;
                    }

                    $stats['checked']++;

                    try {
                        if ($this->payments->reconcile($payment)->status->isFinal()) {
                            $stats['settled']++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $stats['errors']++;
                    }
                }
            });

        // Customer-present attempts left unresolved. A pending charge the gateway accepted (an off-session payment
        // still processing) keeps the 72-hour in-flight rule of PaymentService instead.
        $this->open()
            ->where('created_at', '<=', $cutoff)
            ->where(fn (Builder $q) => $q->where('status', PaymentStatus::RequiresAction)->orWhereNull('provider_reference'))
            ->chunkById(100, function ($chunk) use (&$stats): void {
                foreach ($chunk as $payment) {
                    try {
                        if ($this->payments->abandon($payment)->status === PaymentStatus::Canceled) {
                            $stats['abandoned']++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $stats['errors']++;
                    }
                }
            });

        return $stats;
    }

    /** @return Builder<Payment> unscoped: every account and mode, each payment is then handled inside its own */
    private function open(): Builder
    {
        return Payment::withoutGlobalScopes()
            ->whereNotNull('payment_gateway_id')
            ->whereIn('status', [PaymentStatus::RequiresAction, PaymentStatus::Pending]);
    }

    private function due(Payment $payment, CarbonInterface $now): bool
    {
        if ($payment->reconciled_at === null) {
            return true;
        }

        $interval = max(self::MIN_INTERVAL_SECONDS, intdiv((int) $payment->created_at->diffInSeconds($now, true), 4));

        return $payment->reconciled_at->lte($now->copy()->subSeconds($interval));
    }
}
