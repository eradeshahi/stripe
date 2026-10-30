<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Models\BillingSettings;
use App\Models\Subscription;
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
    public function transition(Subscription $subscription, SubscriptionStatus $to, array $attributes = [], array $previousAttributes = []): void
    {
        $previous = $subscription->status;

        if ($previous === $to && $attributes === []) {
            return;
        }

        $subscription->update(['status' => $to] + $attributes);

        $this->events->record(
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

        $this->transition($subscription, $subscription->trial_end?->isFuture()
            ? SubscriptionStatus::Trialing
            : SubscriptionStatus::Active);

        if ($wasUnpaid && ! $subscription->isCollectionPaused()) {
            $this->releaseHeldInvoices($subscription);
        }
    }

    /** Renewal invoices drafted while the subscription was unpaid are collected now that it is back in good standing. */
    private function releaseHeldInvoices(Subscription $subscription): void
    {
        $invoices = app(InvoiceService::class);

        $subscription->invoices()->where('status', InvoiceStatus::Draft)->where('auto_advance', false)
            ->where('billing_reason', BillingReason::SubscriptionCycle)->oldest()->get()
            ->each(fn ($draft) => $invoices->finalize($draft, true)); // the engine's next dunning pass sends the payment request
    }

    /**
     * @param  ?string  $keepCollecting  a final invoice (cancel with invoice_now) that must still be collected
     */
    public function end(Subscription $subscription, CarbonImmutable $at, array $attributes = [], ?string $keepCollecting = null): void
    {
        $this->transition($subscription, SubscriptionStatus::Canceled, [
            'ended_at' => $at,
            'canceled_at' => $subscription->canceled_at ?? now(),
            'cancel_at_period_end' => false,
        ] + $attributes);

        $this->stopCollection($subscription, $keepCollecting);
    }

    /**
     * Dunning gave up on this subscription's invoices.
     */
    public function applyFinalAction(Subscription $subscription, ?BillingSettings $settings = null): void
    {
        if ($subscription->status->isTerminal()) {
            return;
        }

        match (($settings ?? BillingSettings::current())->final_action) {
            'cancel' => $this->end($subscription, CarbonImmutable::now(), ['cancellation_details' => ['reason' => 'payment_failed']]),
            'unpaid' => $this->transition($subscription, SubscriptionStatus::Unpaid),
            default => null,
        };
    }

    /**
     * An open invoice counts as overdue once its grace window / due date has passed or a failed attempt was reported.
     */
    public function hasOverdueInvoices(Subscription $subscription): bool
    {
        return $subscription->invoices()
            ->where('status', InvoiceStatus::Open)
            ->where(fn ($q) => $q->whereNotNull('dunning_started_at')
                ->orWhere('attempt_count', '>', 0)
                ->orWhere('grace_ends_at', '<=', now())
                ->orWhere('due_date', '<', now()))
            ->exists();
    }

    /**
     * A canceled subscription gets no more payment requests; its unpaid invoices stay open for the merchant to void.
     */
    private function stopCollection(Subscription $subscription, ?string $keepCollecting = null): void
    {
        $invoices = $subscription->invoices()->when($keepCollecting, fn ($q) => $q->whereKeyNot($keepCollecting));

        (clone $invoices)->where('status', InvoiceStatus::Draft)->update(['auto_advance' => false]);

        // dunning_ended_at keeps DunningService from re-scheduling requests or escalating after the end.
        $invoices->where('status', InvoiceStatus::Open)->whereNull('dunning_ended_at')->update([
            'auto_advance' => false, 'next_payment_request_at' => null, 'next_payment_attempt' => null, 'dunning_ended_at' => now(),
        ]);
    }
}
