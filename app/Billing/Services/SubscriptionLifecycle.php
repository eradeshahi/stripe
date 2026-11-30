<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Models\BillingSettings;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;

/**
 * The single place where a subscription's status changes, so every transition emits an event.
 */
class SubscriptionLifecycle
{
    public function __construct(private readonly EventRecorder $events) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function transition(Subscription $subscription, SubscriptionStatus $to, array $attributes = [], array $previousAttributes = []): ?Event
    {
        $previous = $subscription->status;

        if ($previous === $to && $attributes === []) {
            return null;
        }

        $subscription->update(['status' => $to] + $attributes);

        return $this->events->record(
            $to === SubscriptionStatus::Canceled ? 'customer.subscription.deleted' : 'customer.subscription.updated',
            $subscription,
            ($previous !== $to ? ['status' => $previous->value] : []) + $previousAttributes,
        );
    }

    /**
     * Back to good standing once nothing is overdue (called after an invoice is paid or voided).
     */
    public function recover(Subscription $subscription): void
    {
        $recoverable = [SubscriptionStatus::Incomplete, SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid];

        if (! in_array($subscription->status, $recoverable, true) || $this->hasOverdueInvoices($subscription)) {
            return;
        }

        $wasUnpaid = $subscription->status === SubscriptionStatus::Unpaid;
        $suspended = $subscription->access_suspended_at;

        $this->transition(
            $subscription,
            $subscription->trial_end?->isFuture() ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
            $suspended ? ['access_suspended_at' => null] : [],
            $suspended ? ['access_suspended_at' => $suspended->getTimestamp()] : [],
        );

        if ($wasUnpaid) {
            $this->resumeCollection($subscription);
            $this->releaseHeldInvoices($subscription);
        }
    }

    /**
     * Renewal invoices drafted while the subscription was unpaid are collected once it is back in good standing and
     * collection is not paused (otherwise when pause_collection ends). Drafts kept by keep_as_draft are not held.
     */
    public function releaseHeldInvoices(Subscription $subscription): void
    {
        $standing = [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue];

        if (! in_array($subscription->status, $standing, true) || $subscription->isCollectionPaused()) {
            return;
        }

        $invoices = app(InvoiceService::class);

        $subscription->invoices()->where('status', InvoiceStatus::Draft)->whereNotNull('held_at')->oldest()->get()
            ->each(fn ($draft) => $invoices->finalize($draft, true)); // the engine's next dunning pass sends the payment request
    }

    /**
     * Unpaid: no collection attempts on the subscription's open invoices (renewals are held as drafts meanwhile).
     */
    public function holdCollection(Subscription $subscription): void
    {
        $open = $subscription->invoices()->where('status', InvoiceStatus::Open)->whereNull('dunning_ended_at');

        // Still current (not escalated): held_at keeps them from counting as overdue once their grace lapses meanwhile.
        (clone $open)->whereNull('dunning_started_at')->update(['held_at' => now()]);

        $open->update([
            'auto_advance' => false, 'next_payment_request_at' => null, 'next_payment_attempt' => null, 'dunning_ended_at' => now(),
        ]);
    }

    /**
     * Back from unpaid nothing is overdue, so an open invoice whose collection holdCollection() stopped was still
     * current: its requests continue now.
     */
    private function resumeCollection(Subscription $subscription): void
    {
        $stopped = $subscription->invoices()->where('status', InvoiceStatus::Open)->whereNotNull('dunning_ended_at');
        $now = now();

        (clone $stopped)->where('collection_method', CollectionMethod::ChargeAutomatically)
            ->update(['auto_advance' => true, 'dunning_ended_at' => null, 'held_at' => null, 'next_payment_request_at' => $now, 'next_payment_attempt' => $now]);
        $stopped->update(['auto_advance' => true, 'dunning_ended_at' => null, 'held_at' => null]);
    }

    /**
     * Pause (status paused or pause_collection): open invoices stop collection until syncCollectionFreeze() thaws them.
     * Unfreezing shifts each invoice's grace/dunning timeline by the time it was frozen, so paused time never counts.
     */
    public function syncCollectionFreeze(Subscription $subscription): void
    {
        if (! $subscription->isCollectionFrozen() || $subscription->status->isTerminal()) {
            $this->thawCollection($subscription);

            return;
        }

        $subscription->invoices()->where('status', InvoiceStatus::Open)->whereNull('dunning_ended_at')->whereNull('collection_paused_at')
            ->update(['collection_paused_at' => now()]);
    }

    public function thawCollection(Subscription $subscription): void
    {
        $now = CarbonImmutable::now();

        $subscription->invoices()->where('status', InvoiceStatus::Open)->whereNotNull('collection_paused_at')->get()
            ->each(function ($invoice) use ($now): void {
                $seconds = max(0, (int) $invoice->collection_paused_at->diffInSeconds($now, false));
                $shift = fn (?CarbonImmutable $at) => $at?->addSeconds($seconds);

                $invoice->update([
                    'collection_paused_at' => null,
                    'grace_ends_at' => $shift($invoice->grace_ends_at),
                    'dunning_started_at' => $shift($invoice->dunning_started_at),
                    'access_cutoff_at' => $shift($invoice->access_cutoff_at),
                    'next_payment_request_at' => $shift($invoice->next_payment_request_at),
                    'next_payment_attempt' => $shift($invoice->next_payment_attempt),
                    'due_date' => $shift($invoice->due_date),
                ]);
            });
    }

    /**
     * @param  ?string  $keepCollecting  a final invoice (cancel with invoice_now) that must still be collected
     */
    public function end(Subscription $subscription, CarbonImmutable $at, array $attributes = [], ?string $keepCollecting = null): void
    {
        // A renewal draft waiting for late meter events bills a period that already ended: issue it before collection
        // stops, or its usage and claimed pending items would never be billed.
        $subscription->invoices()->where('status', InvoiceStatus::Draft)->where('billing_reason', BillingReason::SubscriptionCycle)
            ->where('auto_advance', true)->whereNotNull('automatically_finalizes_at')->get()
            ->each(function (Invoice $renewal) use ($subscription): void {
                try {
                    app(InvoiceService::class)->finalizeForSubscription($subscription, $renewal);
                } catch (BillingException $e) {
                    report($e);
                }
            });

        $this->transition($subscription, SubscriptionStatus::Canceled, [
            'ended_at' => $at,
            'canceled_at' => $subscription->canceled_at ?? now(),
            'cancel_at_period_end' => false,
        ] + $attributes);

        $this->stopCollection($subscription, $keepCollecting);
        $this->endSchedule($subscription);
        $subscription->items()->with('price')->get()->each(fn (SubscriptionItem $item) => app(UsageAggregator::class)->handOver($item, $at));
    }

    /** A managed subscription that ends outside its schedule (DELETE, dunning, customer deletion) cancels the schedule. */
    public function endSchedule(Subscription $subscription): void
    {
        $schedule = $subscription->schedule_id
            ? SubscriptionSchedule::query()->whereKey($subscription->schedule_id)->where('status', SubscriptionSchedule::ACTIVE)->first()
            : null;

        if (! $schedule) {
            return;
        }

        $schedule->update(['status' => SubscriptionSchedule::CANCELED, 'canceled_at' => CarbonImmutable::now()]);

        $dunning = ($subscription->cancellation_details['reason'] ?? null) === 'payment_failed';
        $this->events->record(
            $dunning ? 'subscription_schedule.aborted' : 'subscription_schedule.canceled',
            $schedule->refresh(),
            ['status' => SubscriptionSchedule::ACTIVE],
        );
    }

    /**
     * Dunning gave up on this subscription's invoices.
     */
    public function applyFinalAction(Subscription $subscription, ?BillingSettings $settings = null): void
    {
        if ($subscription->status->isTerminal()) {
            return;
        }

        $action = ($settings ?? app(DunningPolicies::class)->settingsFor($subscription))->final_action;

        // A paused subscription bills nothing, so it stays paused; resume() brings it back unpaid (overdueStatus()).
        if ($action === 'unpaid' && $subscription->status !== SubscriptionStatus::Paused) {
            $this->transition($subscription, SubscriptionStatus::Unpaid);
            $this->holdCollection($subscription);
        } elseif ($action === 'cancel') {
            $this->end($subscription, CarbonImmutable::now(), ['cancellation_details' => ['reason' => 'payment_failed']]);
        }
    }

    /** The status of a subscription with overdue invoices: unpaid once dunning gave up on one under final_action=unpaid. */
    public function overdueStatus(Subscription $subscription): SubscriptionStatus
    {
        $gaveUp = $subscription->invoices()->where('status', InvoiceStatus::Open)->whereNotNull('dunning_ended_at')->exists();

        return $gaveUp && app(DunningPolicies::class)->settingsFor($subscription)->final_action === 'unpaid' ? SubscriptionStatus::Unpaid : SubscriptionStatus::PastDue;
    }

    /**
     * An open invoice counts as overdue once its grace window / due date has passed or a failed automatic attempt
     * was reported (a send_invoice invoice stays current until its due date).
     */
    public function hasOverdueInvoices(Subscription $subscription): bool
    {
        return $subscription->invoices()
            ->where('status', InvoiceStatus::Open)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('held_at')->whereNull('collection_paused_at'))->orWhereNotNull('dunning_started_at'))
            ->where(fn ($q) => $q->whereNotNull('dunning_started_at')
                ->orWhere(fn ($q) => $q->where('attempt_count', '>', 0)->where('collection_method', CollectionMethod::ChargeAutomatically))
                ->orWhere('grace_ends_at', '<=', now())
                ->orWhere('due_date', '<', now()))
            ->exists();
    }

    /**
     * A canceled subscription gets no more payment requests; its unpaid invoices stay open for the merchant to void.
     */
    public function stopCollection(Subscription $subscription, ?string $keepCollecting = null): void
    {
        $invoices = $subscription->invoices()->when($keepCollecting, fn ($q) => $q->whereKeyNot($keepCollecting));

        (clone $invoices)->where('status', InvoiceStatus::Draft)->update(['auto_advance' => false]);

        // dunning_ended_at keeps DunningService from re-scheduling requests or escalating after the end.
        $invoices->where('status', InvoiceStatus::Open)->whereNull('dunning_ended_at')->update([
            'auto_advance' => false, 'next_payment_request_at' => null, 'next_payment_attempt' => null, 'dunning_ended_at' => now(),
        ]);
    }
}
