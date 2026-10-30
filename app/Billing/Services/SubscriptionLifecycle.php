<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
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
    public function transition(Subscription $subscription, SubscriptionStatus $to, array $attributes = []): void
    {
        $previous = $subscription->status;

        if ($previous === $to && $attributes === []) {
            return;
        }

        $subscription->update(['status' => $to] + $attributes);

        $this->events->record(
            $to === SubscriptionStatus::Canceled ? 'customer.subscription.deleted' : 'customer.subscription.updated',
            $subscription,
            $previous !== $to ? ['status' => $previous->value] : [],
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

        $this->transition($subscription, $subscription->trial_end?->isFuture()
            ? SubscriptionStatus::Trialing
            : SubscriptionStatus::Active);
    }

    public function end(Subscription $subscription, CarbonImmutable $at): void
    {
        $this->transition($subscription, SubscriptionStatus::Canceled, [
            'ended_at' => $at,
            'canceled_at' => $subscription->canceled_at ?? now(),
            'cancel_at_period_end' => false,
        ]);
    }

    /**
     * Dunning gave up on this subscription's invoices.
     */
    public function applyFinalAction(Subscription $subscription): void
    {
        if ($subscription->status->isTerminal()) {
            return;
        }

        match (config('billing.dunning.final_action')) {
            'cancel' => $this->end($subscription, CarbonImmutable::now()),
            'unpaid' => $this->transition($subscription, SubscriptionStatus::Unpaid),
            default => null,
        };
    }

    public function hasOverdueInvoices(Subscription $subscription): bool
    {
        return $subscription->invoices()
            ->where('status', InvoiceStatus::Open)
            ->where(fn ($q) => $q->where('due_date', '<', now())->orWhere('attempt_count', '>', 0))
            ->exists();
    }
}
