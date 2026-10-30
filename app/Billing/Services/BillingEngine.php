<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Period;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The clock of the system. Run it often (billing:advance every minute); every step is idempotent,
 * and a subscription that missed several periods catches up one period at a time.
 */
class BillingEngine
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly DunningService $dunning,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
    ) {}

    public function run(): void
    {
        Account::query()->each(function (Account $account): void {
            foreach ([false, true] as $livemode) {
                try {
                    $this->context->runAs($account, $livemode, fn () => $this->runForContext());
                } catch (Throwable $e) {
                    // One broken account must not stop billing for every other account.
                    report($e);
                }
            }
        });
    }

    private function runForContext(): void
    {
        Subscription::query()
            ->whereIn('status', SubscriptionStatus::billable())
            ->where('current_period_end', '<=', now())
            ->pluck('id')
            ->each(fn (string $id) => $this->advance($id));

        $this->retryDuePayments();
        $this->dunning->sweepOverdueInvoices();
        $this->dunning->expireIncompleteSubscriptions();
    }

    public function advance(string $subscriptionId): void
    {
        while ($this->advanceOnePeriod($subscriptionId)) {
            // keep rolling until the subscription is caught up with the clock
        }
    }

    private function advanceOnePeriod(string $subscriptionId): bool
    {
        $invoice = DB::transaction(function () use ($subscriptionId): Invoice|bool {
            $subscription = Subscription::query()->lockForUpdate()->find($subscriptionId);

            if (! $subscription
                || ! in_array($subscription->status, SubscriptionStatus::billable(), true)
                || $subscription->current_period_end->isFuture()) {
                return false;
            }

            $subscription->load('items.price.product');
            $ended = new Period($subscription->current_period_start, $subscription->current_period_end);
            $wasTrialing = $subscription->status === SubscriptionStatus::Trialing;

            if ($subscription->cancel_at_period_end) {
                $this->closeOut($subscription, $ended, $wasTrialing);
                $this->lifecycle->end($subscription, $ended->end);

                return false;
            }

            $next = new Period($ended->end, $subscription->nextPeriodEnd($ended->end));
            $subscription->update(['current_period_start' => $next->start, 'current_period_end' => $next->end]);

            if ($wasTrialing) {
                $this->lifecycle->transition($subscription, SubscriptionStatus::Active);
                $this->events->record('customer.subscription.trial_ended', $subscription);
            } else {
                $this->events->record('customer.subscription.renewed', $subscription);
            }

            // Usage during a trial is free, so metered items are only billed for paid periods.
            $invoice = $this->invoices->finalize($this->invoices->draftForSubscription(
                $subscription,
                BillingReason::SubscriptionCycle,
                advance: $next,
                arrears: $wasTrialing ? null : $ended,
            ));

            $subscription->update(['latest_invoice_id' => $invoice->id]);

            return $invoice;
        });

        if ($invoice instanceof Invoice && $invoice->isOpen() && $invoice->collection_method === CollectionMethod::ChargeAutomatically) {
            // Outside the period transaction: a provider call must not hold row locks.
            $this->payments->collectOffSession($invoice);
        }

        return $invoice !== false;
    }

    /**
     * Final invoice for a subscription ending at period end: arrears usage and leftover prorations only.
     */
    private function closeOut(Subscription $subscription, Period $ended, bool $wasTrialing): void
    {
        $hasUsage = ! $wasTrialing && $subscription->items->contains(
            fn ($item) => $item->price->isMetered() && $item->usageBetween($ended->start, $ended->end) > 0
        );

        if (! $hasUsage && ! $this->invoices->hasPendingItems($subscription)) {
            return;
        }

        $invoice = $this->invoices->finalize($this->invoices->draftForSubscription(
            $subscription,
            BillingReason::SubscriptionCycle,
            arrears: $wasTrialing ? null : $ended,
        ));

        $subscription->update(['latest_invoice_id' => $invoice->id]);
    }

    private function retryDuePayments(): void
    {
        Invoice::query()
            ->where('status', InvoiceStatus::Open)
            ->where('collection_method', CollectionMethod::ChargeAutomatically)
            ->where('next_payment_attempt', '<=', now())
            ->each(fn (Invoice $invoice) => $this->payments->collectOffSession($invoice));
    }
}
