<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Support\Amount;
use App\Billing\Support\Period;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Subscription billing thresholds (amount_gte): once a period's accrued, not yet invoiced usage reaches the
 * threshold, the usage so far is invoiced mid-period (billing_reason subscription_threshold). Usage already
 * invoiced is excluded from later invoices through each metered item's usage_from.
 */
class BillingThresholdService
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly EventRecorder $events,
        private readonly DunningService $dunning,
        private readonly GatewayResolver $gateways,
        private readonly PaymentService $payments,
        private readonly ProrationService $prorations,
    ) {}

    /**
     * @param  array<string, mixed>|null  $input
     * @return array{amount_gte: int, reset_billing_cycle_anchor: bool}|null
     */
    public static function normalize(?array $input): ?array
    {
        if ($input === null || $input === []) {
            return null;
        }

        $amount = $input['amount_gte'] ?? null;

        if (! is_numeric($amount) || (int) $amount != $amount || $amount < 1 || $amount > Amount::MAX) {
            throw BillingException::invalid('billing_thresholds[amount_gte] must be a positive integer in the smallest currency unit.', 'billing_thresholds');
        }

        return ['amount_gte' => (int) $amount, 'reset_billing_cycle_anchor' => filter_var($input['reset_billing_cycle_anchor'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    /** @return Collection<int, string> subscriptions of the current context that may have crossed their threshold */
    public function candidateIds(?string $customerId = null): Collection
    {
        return Subscription::query()
            ->whereNotNull('billing_thresholds')
            ->where('status', SubscriptionStatus::Active)
            ->whereNull('pause_collection_behavior')
            ->where('current_period_end', '>', now())
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->pluck('id');
    }

    /** Cheap hook for meter event ingestion: a customer without thresholds costs one indexed query. */
    public function afterUsage(string $customerId): void
    {
        foreach ($this->candidateIds($customerId) as $id) {
            try {
                $this->check($id);
            } catch (Throwable $e) {
                // Usage ingestion must succeed whatever happens to billing; the engine retries within a minute.
                report($e);
            }
        }
    }

    /** Invoices the usage so far when the threshold is reached; returns that invoice. */
    public function check(string $subscriptionId): ?Invoice
    {
        $invoice = DB::transaction(function () use ($subscriptionId): ?Invoice {
            $subscription = Subscription::query()->lockForUpdate()->find($subscriptionId);

            if (! $subscription || ! $this->eligible($subscription)) {
                return null;
            }

            $subscription->load('items.price.product');
            $subscription->items->each(fn ($item) => $item->setRelation('subscription', $subscription));

            // Event timestamps have second resolution: usage of the current second stays for the next check, so an
            // event arriving right after the invoice (same second) is never swallowed by it.
            $cut = CarbonImmutable::now()->startOfSecond();
            $accrued = $this->accrued($subscription, $cut);

            return $accrued >= 1 && $accrued >= $subscription->billing_thresholds['amount_gte'] ? $this->invoice($subscription, $cut) : null;
        });

        $invoice && $this->collect($invoice);

        return $invoice;
    }

    private function eligible(Subscription $subscription): bool
    {
        if ($subscription->billing_thresholds === null || $subscription->status !== SubscriptionStatus::Active
            || $subscription->isCollectionPaused() || $subscription->current_period_end->lessThanOrEqualTo(now())) {
            return false;
        }

        // A renewal draft still waiting for late usage owns the usage window that just closed.
        return ! $subscription->invoices()->where('status', InvoiceStatus::Draft)->where('billing_reason', BillingReason::SubscriptionCycle)->exists();
    }

    /** Price of the metered usage reported in the period and not invoiced yet, before discounts and tax. */
    private function accrued(Subscription $subscription, CarbonImmutable $cut): int
    {
        $total = 0;

        foreach ($subscription->items as $item) {
            if ($item->price->isMetered()) {
                $total = Amount::check($total + $item->price->amountForQuantity($item->usageBetween($subscription->current_period_start, $cut), $subscription->currency));
            }
        }

        return $total;
    }

    private function invoice(Subscription $subscription, CarbonImmutable $cut): Invoice
    {
        $metered = $subscription->items->filter(fn ($item) => $item->price->isMetered());
        // The usage_from of each item is applied when its usage is read; a later start here would drop the usage of the others.
        $start = $subscription->current_period_start;
        // A scheduled cancellation would need its own credit for a new period, so it keeps the period as it is.
        $reset = ($subscription->billing_thresholds['reset_billing_cycle_anchor'] ?? false)
            && ! $subscription->cancel_at_period_end && $subscription->cancel_at === null;

        $next = null;
        $event = null;

        if ($reset) {
            // Like billing_cycle_anchor=now: the unused rest of the old period is credited, the new one billed in advance.
            $this->prorations->creditRemaining($subscription, $this->prorations->linesOf($subscription), $cut);
            [$interval, $count] = $subscription->interval();
            $next = new Period($cut, $interval->add($cut, $count));

            $event = $this->lifecycle->transition(
                $subscription,
                $subscription->status,
                [
                    'billing_cycle_anchor' => $cut, 'billing_cycle_anchor_config' => null, 'upcoming_invoice_sent_at' => null,
                    'current_period_start' => $next->start, 'current_period_end' => $next->end,
                ],
                [
                    'billing_cycle_anchor' => $subscription->billing_cycle_anchor->getTimestamp(),
                    'current_period_start' => $subscription->current_period_start->getTimestamp(),
                    'current_period_end' => $subscription->current_period_end->getTimestamp(),
                ],
            );
        }

        $draft = $this->invoices->draftForSubscription($subscription, BillingReason::SubscriptionThreshold, advance: $next, arrears: new Period($start, $cut));
        $metered->each(fn ($item) => $item->update(['usage_from' => $cut]));
        $invoice = $this->invoices->finalizeForSubscription($subscription, $draft);

        $previousLatest = $subscription->latest_invoice_id;
        $subscription->update(['latest_invoice_id' => $invoice->id]);

        $event
            ? $this->events->amend($event, ['latest_invoice' => $invoice->id], ['latest_invoice' => $previousLatest])
            : $this->events->record('customer.subscription.updated', $subscription, ['latest_invoice' => $previousLatest]);

        return $invoice;
    }

    /** Starts collection like a renewal does: payment request, and an off-session attempt where the provider supports it. */
    private function collect(Invoice $invoice): void
    {
        try {
            if ($invoice->status === InvoiceStatus::Open && $this->dunning->process($invoice->id)) {
                $open = Invoice::query()->find($invoice->id);
                $target = $open?->isOpen() && $open->amount_remaining > 0 ? $this->gateways->offSession($open, app(PaymentMethodService::class)->forInvoice($open)) : null;

                if ($target) {
                    $this->payments->collectOffSession($open, $target);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
