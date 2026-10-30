<?php

namespace App\Billing\Services;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

/**
 * What happens when money does not arrive: retries, past_due, and the final action.
 */
class DunningService
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly EventRecorder $events,
    ) {}

    public function paymentFailed(Invoice $invoice): void
    {
        $attempts = $invoice->attempt_count + 1;
        $automatic = $invoice->collection_method === CollectionMethod::ChargeAutomatically;
        $waitDays = $automatic ? (config('billing.dunning.retry_schedule_days')[$attempts - 1] ?? null) : null;

        $invoice->update([
            'attempt_count' => $attempts,
            'next_payment_attempt' => $waitDays !== null ? now()->addDays($waitDays) : null,
        ]);

        $this->events->record('invoice.payment_failed', $invoice);

        // A failed redirect payment on a send_invoice invoice is not overdue yet; the due date decides.
        $subscription = $invoice->subscription;

        if (! $automatic || ! $subscription) {
            return;
        }

        if ($subscription->status === SubscriptionStatus::Active) {
            $this->lifecycle->transition($subscription, SubscriptionStatus::PastDue);
        }

        if ($waitDays === null && $subscription->status !== SubscriptionStatus::Incomplete) {
            $this->giveUp($invoice, $subscription);
        }
    }

    /**
     * send_invoice: overdue invoices push the subscription to past_due, and past the grace period to the final action.
     */
    public function sweepOverdueInvoices(): void
    {
        $graceDays = (int) config('billing.dunning.send_invoice_grace_days');

        Invoice::query()
            ->with('subscription')
            ->where('status', InvoiceStatus::Open)
            ->where('collection_method', CollectionMethod::SendInvoice)
            ->whereNotNull('subscription_id')
            ->where('due_date', '<', now())
            ->each(function (Invoice $invoice) use ($graceDays): void {
                DB::transaction(function () use ($invoice, $graceDays): void {
                    $subscription = $invoice->subscription;

                    if ($subscription->status === SubscriptionStatus::Active) {
                        $this->lifecycle->transition($subscription, SubscriptionStatus::PastDue);
                    }

                    if ($invoice->due_date->addDays($graceDays)->isPast() && $subscription->status !== SubscriptionStatus::Incomplete) {
                        $this->giveUp($invoice, $subscription);
                    }
                });
            });
    }

    /**
     * Subscriptions whose first invoice was never paid expire, and that invoice is voided.
     */
    public function expireIncompleteSubscriptions(): void
    {
        $cutoff = now()->subHours((int) config('billing.incomplete_expires_after_hours'));

        Subscription::query()
            ->with('latestInvoice')
            ->where('status', SubscriptionStatus::Incomplete)
            ->where('created_at', '<', $cutoff)
            ->each(function (Subscription $subscription): void {
                DB::transaction(function () use ($subscription): void {
                    $this->lifecycle->transition($subscription, SubscriptionStatus::IncompleteExpired, ['ended_at' => now()]);

                    if ($subscription->latestInvoice?->isOpen()) {
                        $this->invoices->void($subscription->latestInvoice);
                    }
                });
            });
    }

    private function giveUp(Invoice $invoice, Subscription $subscription): void
    {
        if (config('billing.dunning.mark_invoice_uncollectible') && $invoice->isOpen()) {
            $this->invoices->markUncollectible($invoice);
        }

        $this->lifecycle->applyFinalAction($subscription);
    }
}
