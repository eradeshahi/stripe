<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Billing\Support\Period;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The clock of the system. Run it often (billing:advance every minute); every step is idempotent and
 * row-locked, and a subscription that missed several periods catches up one period at a time.
 */
class BillingEngine
{
    /** Periods one subscription may roll in a single run; the rest waits for the next run. */
    private const MAX_PERIODS_PER_RUN = 12;

    private const TRIAL_WILL_END_DAYS = 3;

    /** @var array{int, int}|null */
    private ?array $shard = null;

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly GatewayResolver $gateways,
        private readonly DunningService $dunning,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly ProrationService $prorations,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array{int, int}|null  $shard  [index, count]: several processes may split one pass; an id belongs to
     *                                       exactly one shard and every step is row-locked, so shards never collide
     */
    public function run(?array $shard = null): void
    {
        $this->shard = $shard;

        try {
            $this->runAccounts();
        } finally {
            $this->shard = null;
        }
    }

    private function runAccounts(): void
    {
        Account::query()->each(function (Account $account): void {
            foreach ([false, true] as $livemode) {
                try {
                    $this->context->runAs($account, $livemode, fn () => $this->clock->engineScoped(null, fn () => $this->runForContext()));
                } catch (Throwable $e) {
                    // One broken account must not stop billing for every other account.
                    report($e);
                }
            }
        });
    }

    /** Processes only the customers of one test clock; the caller pins the clock's time (Clock::at). */
    public function runClock(string $clockId): void
    {
        $this->clock->engineScoped($clockId, fn () => $this->runForContext());
    }

    private function runForContext(): void
    {
        $this->dunning->expirableIncompleteIds()->filter($this->inShard(...))->each(fn (string $id) => $this->guarded(fn () => $this->dunning->expireIncomplete($id)));
        // Before advance(): an expired pending update must be dropped (and its invoice voided) before the period rolls.
        $this->guarded(fn () => app(PendingUpdateService::class)->expireDue($this->inShard(...)));
        $this->resumePausedCollections();
        $this->resumeScheduledPauses();
        $this->notifyTrialsEnding();
        $this->notifyUpcomingInvoices();
        $this->notifyInvoicesDueSoon();
        $this->guarded(fn () => app(CustomerReminders::class)->remindRenewals($this->inShard(...)));
        // Schedules and quotes are small, order-sensitive sets: the first shard owns them.
        if (($this->shard[0] ?? 0) === 0) {
            $this->guarded(fn () => app(QuoteService::class)->expireDue());
            $this->guarded(fn () => app(QuoteService::class)->notifyExpiring());
            $this->guarded(fn () => app(ScheduleRunner::class)->advance());
            $this->guarded(fn () => app(ScheduleRunner::class)->notifyExpiring());
        }

        $this->dueSubscriptionIds()->filter($this->inShard(...))
            ->each(fn (string $id) => $this->guarded(fn () => $this->advance($id)));

        $thresholds = app(BillingThresholdService::class);
        $thresholds->candidateIds()->filter($this->inShard(...))->each(fn (string $id) => $this->guarded(fn () => $thresholds->check($id)));
        ($this->shard[0] ?? 0) === 0 && $this->guarded(fn () => app(CreditGrantService::class)->sweepExpired());

        $this->invoices->dueDraftIds()->filter($this->inShard(...))->each(fn (string $id) => $this->guarded(fn () => $this->invoices->finalizeDueDraft($id)));

        $this->dunning->dueInvoiceIds()->filter($this->inShard(...))->each(fn (string $id) => $this->guarded(function () use ($id): void {
            if ($this->dunning->process($id)) {
                $this->attemptOffSession($id);
            }
        }));
    }

    /**
     * One index range per condition: a single query with the ORs scans the whole tenant partition.
     *
     * @return Collection<int, string>
     */
    private function dueSubscriptionIds(): Collection
    {
        $billable = fn () => Subscription::query()->whereIn('status', SubscriptionStatus::billable());

        return $billable()->where('current_period_end', '<=', now())->pluck('id')
            ->merge($billable()->where('cancel_at', '<=', now())->pluck('id'))
            ->merge(Subscription::query()->where('status', SubscriptionStatus::Paused)->where('cancel_at', '<=', now())->pluck('id'))
            ->unique()->values();
    }

    public function advance(string $subscriptionId): void
    {
        for ($i = 0; $i < self::MAX_PERIODS_PER_RUN && $this->advanceOnePeriod($subscriptionId); $i++) {
            // keep rolling until the subscription is caught up with the clock
        }
    }

    private function advanceOnePeriod(string $subscriptionId): bool
    {
        [$continue, $invoice, $requested] = DB::transaction(function () use ($subscriptionId): array {
            $subscription = Subscription::query()->lockForUpdate()->find($subscriptionId);

            $paused = $subscription?->status === SubscriptionStatus::Paused;

            if (! $subscription || (! $paused && ! in_array($subscription->status, SubscriptionStatus::billable(), true))) {
                return [false, null, false];
            }

            $now = CarbonImmutable::now();
            // A paused subscription does not roll, but its scheduled cancellation still happens.
            $endAt = $paused ? $subscription->cancel_at : $this->endsAt($subscription);

            if ($endAt !== null && $endAt->lessThanOrEqualTo($now)) {
                return $this->finish($subscription, $endAt);
            }

            if ($paused || $subscription->current_period_end->greaterThan($now)) {
                return [false, null, false];
            }

            $this->dunning->finishDueBy($subscription, $subscription->current_period_end);
            $subscription->refresh();

            if (! in_array($subscription->status, SubscriptionStatus::billable(), true)) {
                return [false, null, false];
            }

            return $this->roll($subscription);
        });

        if ($requested) {
            // Outside the period transaction: a provider call must not hold row locks.
            $this->attemptOffSession($invoice->id);
        }

        return $continue;
    }

    /**
     * Renewal: new period, invoice (licensed in advance, metered in arrears), and the first payment request.
     *
     * @return array{bool, ?Invoice, bool}
     */
    private function roll(Subscription $subscription): array
    {
        $subscription->load('items.price.product');
        $ended = new Period($subscription->current_period_start, $subscription->current_period_end);
        $wasTrialing = $subscription->status === SubscriptionStatus::Trialing;

        if ($wasTrialing && ! $subscription->hasPaymentMethod()) {
            $behavior = $subscription->missingPaymentMethodBehavior();

            if ($behavior === 'cancel') {
                $this->lifecycle->end($subscription, $ended->end);

                return [false, null, false];
            }

            if ($behavior === 'pause') {
                $this->lifecycle->transition($subscription, SubscriptionStatus::Paused, ['paused_at' => $ended->end, 'pause_proration_behavior' => 'none']);
                $this->lifecycle->syncCollectionFreeze($subscription);
                $this->events->record('customer.subscription.paused', $subscription);

                return [false, null, false];
            }
        }

        $next = new Period($ended->end, $subscription->nextPeriodEnd($ended->end));
        $stub = $wasTrialing ? $this->invoices->stubOf($subscription, $next) : null;

        $renewed = $this->lifecycle->transition(
            $subscription,
            $wasTrialing ? SubscriptionStatus::Active : $subscription->status,
            ['current_period_start' => $next->start, 'current_period_end' => $next->end, 'upcoming_invoice_sent_at' => null],
            ['current_period_start' => $ended->start->getTimestamp(), 'current_period_end' => $ended->end->getTimestamp()],
        );

        $cancelAt = $subscription->cancel_at;

        if (! $subscription->cancel_at_period_end && $cancelAt && $cancelAt->greaterThan($ended->end) && $cancelAt->lessThan($next->end)) {
            // The new period is billed in advance but the subscription ends inside it.
            $this->prorations->creditRemaining($subscription, $this->prorations->linesOf($subscription), $cancelAt, ['source' => 'cancel_at'], $stub ?? $next);
        }

        $held = $subscription->status === SubscriptionStatus::Unpaid || $subscription->pause_collection_behavior !== null;
        $metered = ! $wasTrialing && ! $held && $subscription->items->contains(fn ($item) => $item->price->isMetered());

        // Usage during a trial is free, so metered items are only billed for paid periods.
        $draft = $this->invoices->draftForSubscription(
            $subscription,
            BillingReason::SubscriptionCycle,
            advance: $next,
            arrears: $wasTrialing ? null : $ended,
            fullPeriod: $stub,
            deferUsage: $metered,
        );

        // A draft with automatically_finalizes_at waits for late meter events; finalizeDueDraft() settles it.
        $invoice = $draft->automatically_finalizes_at !== null ? $draft : $this->settle($subscription, $draft);

        $this->events->amend($renewed, ['latest_invoice' => $invoice->id], ['latest_invoice' => $subscription->latest_invoice_id]);
        $subscription->update(['latest_invoice_id' => $invoice->id]);

        return [true, $invoice, $this->requestPayment($invoice, $ended->end)];
    }

    /**
     * The subscription ends: cancel_at / cancel_at_period_end. Only arrears usage and pending items are billed.
     *
     * @return array{bool, ?Invoice, bool}
     */
    private function finish(Subscription $subscription, CarbonImmutable $endAt): array
    {
        $subscription->load('items.price.product');
        // Usage after a pause is not billed: a paused subscription's period ended when it was paused.
        $billedUntil = $subscription->status === SubscriptionStatus::Paused && $subscription->paused_at ? $endAt->min($subscription->paused_at) : $endAt;
        $ended = new Period($subscription->current_period_start, $billedUntil->max($subscription->current_period_start));
        $wasTrialing = $subscription->status === SubscriptionStatus::Trialing;

        $this->lifecycle->end($subscription, $endAt);

        $hasUsage = ! $wasTrialing && $subscription->items->contains(
            fn ($item) => $item->price->isMetered() && $item->usageBetween($ended->start, $ended->end) > 0
        );

        if (! $hasUsage && ! $this->invoices->hasPendingItems($subscription)) {
            return [false, null, false];
        }

        $invoice = $this->settle($subscription, $this->invoices->draftForSubscription(
            $subscription,
            BillingReason::SubscriptionCycle,
            arrears: $wasTrialing ? null : $ended,
        ));

        $subscription->update(['latest_invoice_id' => $invoice->id]);

        return [false, $invoice, $this->requestPayment($invoice)];
    }

    /**
     * Apply what the subscription's state says about a freshly built invoice: unpaid subscriptions and
     * pause_collection=keep_as_draft leave it a draft, the other pause behaviors finalize and close it.
     */
    private function settle(Subscription $subscription, Invoice $invoice): Invoice
    {
        if ($subscription->status === SubscriptionStatus::Unpaid) {
            return $this->invoices->hold($invoice);
        }

        return $this->invoices->finalizeForSubscription($subscription, $invoice);
    }

    /** Starts collection for the new invoice; true when the provider should now try to charge it. */
    private function requestPayment(Invoice $invoice, ?CarbonImmutable $renewedAt = null): bool
    {
        return $invoice->status === InvoiceStatus::Open && $this->dunning->process($invoice->id, $renewedAt);
    }

    /**
     * When a subscription ends: cancel_at, or the period end for cancel_at_period_end.
     */
    private function endsAt(Subscription $subscription): ?CarbonImmutable
    {
        if ($subscription->cancel_at_period_end) {
            return $subscription->current_period_end;
        }

        return $subscription->cancel_at?->lessThanOrEqualTo($subscription->current_period_end) ? $subscription->cancel_at : null;
    }

    private function resumePausedCollections(): void
    {
        Subscription::query()
            ->whereNotNull('pause_collection_behavior')
            ->where('pause_collection_resumes_at', '<=', now())
            ->pluck('id')->filter($this->inShard(...))
            ->each(fn (string $id) => $this->guarded(fn () => DB::transaction(function () use ($id): void {
                $subscription = Subscription::query()->lockForUpdate()->find($id);

                if (! $subscription?->pause_collection_behavior || $subscription->status->isTerminal()) {
                    return;
                }

                $this->lifecycle->transition(
                    $subscription,
                    $subscription->status,
                    ['pause_collection_behavior' => null, 'pause_collection_resumes_at' => null],
                    ['pause_collection' => [
                        'behavior' => $subscription->pause_collection_behavior,
                        'resumes_at' => $subscription->pause_collection_resumes_at?->getTimestamp(),
                    ]],
                );
                $this->lifecycle->syncCollectionFreeze($subscription);
                $this->lifecycle->releaseHeldInvoices($subscription);
            })));
    }

    /** POST /pause with resumes_at: the subscription resumes on its own, starting a new period at that moment. */
    private function resumeScheduledPauses(): void
    {
        Subscription::query()
            ->where('status', SubscriptionStatus::Paused)
            ->where('pause_resumes_at', '<=', now())
            ->pluck('id')->filter($this->inShard(...))
            ->each(fn (string $id) => $this->guarded(fn () => app(SubscriptionService::class)->resumeScheduled($id)));
    }

    private function notifyTrialsEnding(): void
    {
        Subscription::query()
            ->where('status', SubscriptionStatus::Trialing)
            ->whereNull('trial_will_end_sent_at')
            ->where('trial_end', '<=', now()->addDays(self::TRIAL_WILL_END_DAYS))
            ->pluck('id')->filter($this->inShard(...))
            ->each(fn (string $id) => $this->guarded(fn () => DB::transaction(function () use ($id): void {
                $subscription = Subscription::query()->lockForUpdate()->find($id);

                if ($subscription?->status !== SubscriptionStatus::Trialing || $subscription->trial_will_end_sent_at) {
                    return;
                }

                $subscription->update(['trial_will_end_sent_at' => now()]);
                $this->events->record('customer.subscription.trial_will_end', $subscription);
            })));
    }

    /**
     * invoice.upcoming once per period, N days before the renewal, with the preview of the invoice as payload.
     * Not for send_invoice subscriptions, ones that end this period, or paused collection.
     */
    private function notifyUpcomingInvoices(): void
    {
        $days = (int) config('billing.collection.upcoming_invoice_days', 7);

        if ($days < 1) {
            return;
        }

        Subscription::query()
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing])
            ->where('collection_method', CollectionMethod::ChargeAutomatically)
            ->where('cancel_at_period_end', false)
            ->whereNull('pause_collection_behavior')
            ->where('current_period_end', '<=', now()->addDays($days))
            ->where('current_period_end', '>', now())
            ->where(fn ($q) => $q->whereNull('upcoming_invoice_sent_at')->orWhereColumn('upcoming_invoice_sent_at', '<', 'current_period_start'))
            ->pluck('id')->filter($this->inShard(...))
            ->each(fn (string $id) => $this->guarded(fn () => DB::transaction(function () use ($id, $days): void {
                $subscription = Subscription::query()->lockForUpdate()->find($id);

                if (! $subscription
                    || ! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)
                    || $subscription->cancel_at_period_end
                    || $subscription->pause_collection_behavior !== null
                    || ($subscription->cancel_at && $subscription->cancel_at->lessThanOrEqualTo($subscription->current_period_end))
                    || $subscription->current_period_end->greaterThan(now()->addDays($days))
                    || ($subscription->upcoming_invoice_sent_at && $subscription->upcoming_invoice_sent_at->greaterThanOrEqualTo($subscription->current_period_start))) {
                    return;
                }

                $preview = app(InvoicePreviewService::class)->preview(['subscription' => $subscription->id]);

                $subscription->update(['upcoming_invoice_sent_at' => now()]);
                $this->events->record('invoice.upcoming', $preview);
            })));
    }

    /** invoice.will_be_due once per invoice, N days before the due date of an open send_invoice invoice. */
    private function notifyInvoicesDueSoon(): void
    {
        $days = (int) config('billing.collection.will_be_due_days', 3);

        if ($days < 1) {
            return;
        }

        $due = fn ($q) => $q->where('status', InvoiceStatus::Open)
            ->where('collection_method', CollectionMethod::SendInvoice)
            ->where('amount_remaining', '>', 0)
            ->whereNull('will_be_due_sent_at')
            ->whereNull('collection_paused_at')
            ->where('due_date', '>', now())
            ->where('due_date', '<=', now()->addDays($days));

        Invoice::query()->where($due)->pluck('id')->filter($this->inShard(...))
            ->each(fn (string $id) => $this->guarded(fn () => DB::transaction(function () use ($id, $due): void {
                $invoice = Invoice::query()->where($due)->lockForUpdate()->find($id);

                if ($invoice) {
                    $invoice->update(['will_be_due_sent_at' => now()]);
                    $this->events->record('invoice.will_be_due', $invoice);
                }
            })));
    }

    /**
     * Only a gateway that can charge the invoice's payment method without the customer takes part; with none, the
     * invoice waits for the merchant's payment report and no driver is called.
     */
    private function attemptOffSession(string $invoiceId): void
    {
        $this->guarded(function () use ($invoiceId): void {
            $invoice = Invoice::query()->find($invoiceId);

            $target = $invoice?->isOpen() && $invoice->amount_remaining > 0
                ? $this->gateways->offSession($invoice, app(PaymentMethodService::class)->forInvoice($invoice))
                : null;

            if ($target) {
                $this->payments->collectOffSession($invoice, $target);
            }
        });
    }

    private function inShard(string $id): bool
    {
        return $this->shard === null || crc32($id) % $this->shard[1] === $this->shard[0];
    }

    private function guarded(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
