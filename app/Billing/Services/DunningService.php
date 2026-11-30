<?php

namespace App\Billing\Services;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Models\BillingSettings;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Collection for open invoices when the merchant (not us) moves the money.
 *
 * Timeline of a charge_automatically invoice, all driven by columns on the invoice:
 *   start      grace_ends_at = now + grace; first invoice.payment_requested
 *   grace      re-request every payment_request_interval_hours
 *   escalate   grace over and still unpaid: subscription past_due, invoice.overdue, dunning_started_at set
 *   dunning    re-request on dunning_retry_days after dunning_started_at
 *   cutoff     access_cutoff_days after dunning_started_at (optional): access ends, requests go on
 *   final      dunning_max_days after dunning_started_at: final action, optional uncollectible
 * The schedule is the subscription's dunning policy, else its customer's, else the account's (DunningPolicies).
 * send_invoice invoices skip the requests and use their due date as the end of "grace".
 */
class DunningService
{
    private const HARD_DECLINES = [
        'incorrect_number', 'lost_card', 'pickup_card', 'stolen_card', 'revocation_of_authorization',
        'revocation_of_all_authorizations', 'authentication_required', 'highest_risk_level', 'transaction_not_allowed',
    ];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly EventRecorder $events,
        private readonly DunningPolicies $policies,
    ) {}

    /**
     * A failed attempt reported by the merchant (or a provider). The first one starts dunning right away;
     * later ones are only recorded, they never move the schedule.
     */
    public function paymentFailed(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            [$subscription, $locked] = $this->lockPair($invoice->id, $invoice->subscription_id);
            $invoice->setRawAttributes($locked->getAttributes(), true);

            $invoice->update(['attempt_count' => $invoice->attempt_count + 1]);
            $this->events->record('invoice.payment_failed', $invoice);

            $automatic = $invoice->collection_method === CollectionMethod::ChargeAutomatically;

            if ($automatic && $invoice->isOpen()) {
                $this->invoices->setDelinquent($invoice, true);
            }

            // A failed customer-present payment on a send_invoice invoice is not overdue yet; the due date decides.
            if (! $invoice->isOpen() || ! $automatic || ! $subscription || $subscription->status->isTerminal()
                || $subscription->status === SubscriptionStatus::Incomplete || $this->frozen($invoice, $subscription)
                || $subscription->awaitsPendingUpdatePayment($invoice)
                || $invoice->dunning_started_at || $invoice->dunning_ended_at) {
                return;
            }

            $now = CarbonImmutable::now();
            $settings = $this->policies->settingsFor($subscription);
            $invoice->forceFill(['grace_ends_at' => $invoice->grace_ends_at ?? $now, 'dunning_started_at' => $now, 'access_cutoff_at' => $this->cutoffAfter($now, $settings)]);
            $this->schedule($invoice, $this->nextRequestAfter($invoice, $now, $settings));
            $this->markPastDue($subscription);
        });
    }

    /**
     * Manual re-emit of invoice.payment_requested; the schedule (next request, grace, dunning) is left as it is.
     */
    public function requestNow(Invoice $invoice): Invoice
    {
        DB::transaction(function () use ($invoice): void {
            [$subscription, $locked] = $this->lockPair($invoice->id, $invoice->subscription_id);
            $invoice->setRawAttributes($locked->getAttributes(), true);

            if (! $invoice->isOpen() || $invoice->collection_method !== CollectionMethod::ChargeAutomatically) {
                throw BillingException::invalid('Only open invoices with collection_method=charge_automatically can be requested for payment.');
            }

            if ($this->frozen($invoice, $subscription)) {
                throw BillingException::state('Collection of this invoice is paused with its subscription; resume the subscription (or unset pause_collection) first.');
            }

            if ($invoice->grace_ends_at === null) {
                $this->process($invoice->id);

                return;
            }

            $this->emitRequest($invoice, $invoice->payment_request_count + 1, $invoice->next_payment_request_at, $subscription);
        });

        return $invoice->refresh();
    }

    /**
     * Ids of open invoices that need a collection step now.
     *
     * @return Collection<int, string>
     */
    public function dueInvoiceIds(): Collection
    {
        $now = CarbonImmutable::now();
        $finalCutoff = $now->subDays($this->policies->shortestMaxDays());
        $keepingAccess = Subscription::query()->where('status', SubscriptionStatus::PastDue)->whereNull('access_suspended_at')->select('id');

        return Invoice::query()
            ->where('status', InvoiceStatus::Open)
            ->whereNull('dunning_ended_at')
            ->whereNull('collection_paused_at')
            ->where(fn ($q) => $q->whereNull('grace_ends_at')
                ->orWhere('next_payment_request_at', '<=', $now)
                ->orWhere(fn ($q) => $q->whereNull('dunning_started_at')->where('grace_ends_at', '<=', $now))
                ->orWhere('dunning_started_at', '<=', $finalCutoff)
                ->orWhere(fn ($q) => $q->where('access_cutoff_at', '<=', $now)->whereIn('subscription_id', $keepingAccess)))
            ->pluck('id');
    }

    /**
     * Run every step of one invoice that is due, in order. Safe to call repeatedly and concurrently.
     * Returns true when a payment request went out, i.e. a provider that can charge off-session should try now.
     * $renewedAt (the period boundary of a renewal) anchors the grace window, so a late engine run cannot extend it.
     */
    public function process(string $invoiceId, ?CarbonImmutable $renewedAt = null): bool
    {
        return DB::transaction(function () use ($invoiceId, $renewedAt): bool {
            $subscriptionId = Invoice::query()->whereKey($invoiceId)->value('subscription_id');
            [$subscription, $invoice] = $this->lockPair($invoiceId, $subscriptionId);

            if (! $invoice?->isOpen() || $invoice->dunning_ended_at || $this->frozen($invoice, $subscription)) {
                return false;
            }

            $settings = $this->policies->settingsFor($subscription);
            $requested = false;

            for ($i = 0; $i < 25 && ($step = $this->nextStep($invoice, $subscription, $settings)) !== null; $i++) {
                match ($step) {
                    'start' => $requested = $this->start($invoice, $subscription, $settings, $renewedAt) || $requested,
                    'request' => $requested = $this->request($invoice, $subscription, $settings) || $requested,
                    'escalate' => $this->escalate($invoice, $subscription, $settings),
                    'cutoff' => $this->cutOffAccess($invoice, $subscription),
                    'final' => $this->giveUp($invoice, $subscription, $settings),
                };

                if ($step === 'final') {
                    break;
                }
            }

            return $requested;
        });
    }

    /** @return Collection<int, string> incomplete subscriptions whose expiry is due */
    public function expirableIncompleteIds(): Collection
    {
        $cutoff = CarbonImmutable::now()->subHours(BillingSettings::current()->incomplete_expiry_hours);

        return Subscription::query()
            ->where('status', SubscriptionStatus::Incomplete)
            ->where('created_at', '<=', $cutoff)
            ->pluck('id');
    }

    /**
     * The subscription's first invoice stayed unpaid: it expires, and that invoice is voided.
     */
    public function expireIncomplete(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $subscription = Subscription::query()->lockForUpdate()->find($id);

            if ($subscription?->status !== SubscriptionStatus::Incomplete) {
                return;
            }

            $this->lifecycle->transition($subscription, SubscriptionStatus::IncompleteExpired, ['ended_at' => now()]);

            $invoice = $subscription->latestInvoice;

            if ($invoice?->isOpen() && $invoice->amount_paid <= 0) {
                $this->invoices->void($invoice);
            }

            // A partially paid first invoice cannot be voided, but it is not dunned either.
            $this->lifecycle->stopCollection($subscription);
        });
    }

    /**
     * Runs the collection of this subscription's invoices whose final action was due by $moment, so a
     * catch-up applies a missed final action before renewing the period that ends at $moment.
     */
    public function finishDueBy(Subscription $subscription, CarbonImmutable $moment): void
    {
        $maxDays = $this->policies->settingsFor($subscription)->dunning_max_days;

        $subscription->invoices()
            ->where('status', InvoiceStatus::Open)
            ->whereNull('dunning_ended_at')
            ->whereNull('collection_paused_at')
            ->whereNotNull('grace_ends_at')
            ->get()
            ->filter(fn (Invoice $invoice) => ($invoice->dunning_started_at ?? $invoice->grace_ends_at)->addDays($maxDays)->lessThanOrEqualTo($moment))
            ->each(fn (Invoice $invoice) => $this->process($invoice->id));
    }

    /** A paused subscription's invoice does nothing; one that reaches collection meanwhile is frozen too. */
    private function frozen(Invoice $invoice, ?Subscription $subscription): bool
    {
        if ($invoice->collection_paused_at !== null) {
            return true;
        }

        if (! $subscription?->isCollectionFrozen() || $subscription->status->isTerminal()) {
            return false;
        }

        $invoice->update(['collection_paused_at' => now()]);

        return true;
    }

    private function nextStep(Invoice $invoice, ?Subscription $subscription, BillingSettings $settings): ?string
    {
        if ($invoice->grace_ends_at === null) {
            return 'start';
        }

        $now = CarbonImmutable::now();
        $due = [];

        if ($invoice->dunning_started_at !== null) {
            $due['final'] = $invoice->dunning_started_at->addDays($settings->dunning_max_days);

            // Past the deadline there is no point in asking once more.
            if ($due['final']->lessThanOrEqualTo($now)) {
                return 'final';
            }

            if ($invoice->access_cutoff_at !== null && $subscription?->status === SubscriptionStatus::PastDue && $subscription->access_suspended_at === null) {
                $due['cutoff'] = $invoice->access_cutoff_at;
            }
        } elseif ($subscription?->status !== SubscriptionStatus::Incomplete && ! $subscription?->awaitsPendingUpdatePayment($invoice)) {
            $due['escalate'] = $invoice->grace_ends_at;

            // A grace request missed until grace ended is stale; escalation schedules the dunning ones.
            if ($due['escalate']->lessThanOrEqualTo($now)) {
                return 'escalate';
            }
        }

        if ($invoice->next_payment_request_at !== null) {
            $due['request'] = $invoice->next_payment_request_at;
        }

        $due = array_filter($due, fn (CarbonImmutable $at) => $at->lessThanOrEqualTo($now));
        asort($due);

        return array_key_first($due);
    }

    private function start(Invoice $invoice, ?Subscription $subscription, BillingSettings $settings, ?CarbonImmutable $renewedAt = null): bool
    {
        $now = CarbonImmutable::now();

        if ($invoice->collection_method === CollectionMethod::SendInvoice) {
            $invoice->update(['grace_ends_at' => $invoice->due_date ?? $now]);

            return false;
        }

        // A pending update's invoice is requested until the update expires, and never escalates.
        $pendingUpdate = (bool) $subscription?->awaitsPendingUpdatePayment($invoice);
        $graceEnd = match (true) {
            $subscription?->status === SubscriptionStatus::Incomplete => $subscription->created_at->toImmutable()->addHours($settings->incomplete_expiry_hours),
            $pendingUpdate => $subscription->pending_update_expires_at,
            default => ($renewedAt?->min($now) ?? $now)->addHours($settings->renewal_grace_hours),
        };

        $invoice->update(['grace_ends_at' => $graceEnd]);

        if ($subscription?->status !== SubscriptionStatus::Incomplete && ! $pendingUpdate && $graceEnd->lessThanOrEqualTo($now)) {
            return $this->startLate($invoice, $subscription, $settings, $now);
        }

        $this->emitRequest($invoice, 1, $this->nextRequestAfter($invoice, $now, $settings), $subscription);

        return true;
    }

    /**
     * The renewal ran after its grace window had already ended (engine downtime): past_due now, and one request
     * in the dunning phase right away unless the final action is due as well.
     */
    private function startLate(Invoice $invoice, ?Subscription $subscription, BillingSettings $settings, CarbonImmutable $now): bool
    {
        $this->escalate($invoice, $subscription, $settings);

        if ($invoice->dunning_started_at->addDays($settings->dunning_max_days)->lessThanOrEqualTo($now)) {
            return false;
        }

        $next = $invoice->next_payment_request_at;

        while ($next !== null && $next->lessThanOrEqualTo($now)) {
            $next = $this->nextRequestAfter($invoice, $next, $settings);
        }

        $this->emitRequest($invoice, $invoice->payment_request_count + 1, $next, $subscription);

        return true;
    }

    /**
     * A due request. When several were missed (downtime, a jumped clock) one request goes out
     * and its attempt number covers the skipped ones.
     */
    private function request(Invoice $invoice, ?Subscription $subscription, BillingSettings $settings): bool
    {
        $now = CarbonImmutable::now();
        $scheduled = $invoice->next_payment_request_at;
        $skipped = 0;

        while (($next = $this->nextRequestAfter($invoice, $scheduled, $settings)) !== null && $next->lessThanOrEqualTo($now)) {
            $scheduled = $next;
            $skipped++;
        }

        $this->emitRequest($invoice, $invoice->payment_request_count + 1 + $skipped, $next, $subscription);

        return true;
    }

    private function escalate(Invoice $invoice, ?Subscription $subscription, BillingSettings $settings): void
    {
        $since = $invoice->grace_ends_at;
        $skipped = 0;

        // Grace requests missed until grace ended are not sent any more, but their attempt numbers stay used.
        for ($at = $invoice->next_payment_request_at; $at !== null; $at = $this->nextRequestAfter($invoice, $at, $settings)) {
            $skipped++;
        }

        $invoice->forceFill([
            'dunning_started_at' => $since,
            'access_cutoff_at' => $this->cutoffAfter($since, $settings),
            'payment_request_count' => $invoice->payment_request_count + $skipped,
        ]);
        $this->schedule($invoice, $this->nextRequestAfter($invoice, $since, $settings));

        if ($subscription) {
            $this->markPastDue($subscription);
        }

        $this->invoices->setDelinquent($invoice, true);
        $this->events->record('invoice.overdue', $invoice);
    }

    /**
     * Access ends while collection goes on (status stays past_due, so Stripe-shaped clients see no change). Anchored
     * to the dunning timeline, not to when this run happened; a payment that clears every overdue invoice restores it.
     */
    private function cutOffAccess(Invoice $invoice, Subscription $subscription): void
    {
        $this->lifecycle->transition($subscription, $subscription->status, ['access_suspended_at' => $invoice->access_cutoff_at], ['access_suspended_at' => null]);
    }

    private function cutoffAfter(CarbonImmutable $dunningStart, BillingSettings $settings): ?CarbonImmutable
    {
        return $settings->access_cutoff_days === null ? null : $dunningStart->addDays($settings->access_cutoff_days);
    }

    private function giveUp(Invoice $invoice, ?Subscription $subscription, BillingSettings $settings): void
    {
        $invoice->update(['dunning_ended_at' => now(), 'next_payment_request_at' => null, 'next_payment_attempt' => null]);

        if ($subscription) {
            $this->lifecycle->applyFinalAction($subscription, $settings);
        }

        if ($settings->mark_uncollectible && $invoice->refresh()->isOpen()) {
            $this->invoices->markUncollectible($invoice, manual: false);
        }
    }

    private function markPastDue(Subscription $subscription): void
    {
        if ($subscription->status === SubscriptionStatus::Active) {
            $this->lifecycle->transition($subscription, SubscriptionStatus::PastDue);
        }
    }

    /**
     * The request after the one scheduled at $from: every interval during grace, the retry days during dunning.
     */
    private function nextRequestAfter(Invoice $invoice, CarbonImmutable $from, BillingSettings $settings): ?CarbonImmutable
    {
        if ($invoice->dunning_started_at === null) {
            $next = $from->addHours($settings->payment_request_interval_hours);

            return $next->lessThan($invoice->grace_ends_at) ? $next : null;
        }

        foreach ($settings->dunning_retry_days as $days) {
            $at = $invoice->dunning_started_at->addDays($days);

            if ($at->greaterThan($from)) {
                return $at;
            }
        }

        return null;
    }

    private function schedule(Invoice $invoice, ?CarbonImmutable $next): void
    {
        $invoice->update(['next_payment_request_at' => $next, 'next_payment_attempt' => $next]);
    }

    private function emitRequest(Invoice $invoice, int $attempt, ?CarbonImmutable $next, ?Subscription $subscription): void
    {
        $now = CarbonImmutable::now();
        $this->schedule($invoice, $next);
        $invoice->update(['payment_request_count' => $attempt]);

        $settings = $this->policies->settingsFor($subscription);
        $incomplete = $subscription?->status === SubscriptionStatus::Incomplete;
        $dunning = $invoice->dunning_started_at !== null;
        $deadline = $dunning
            ? $invoice->dunning_started_at->addDays($settings->dunning_max_days)
            : $invoice->grace_ends_at;

        $lastError = $invoice->last_payment_error
            ? ['code' => $invoice->last_payment_error['code'] ?? null, 'message' => $invoice->last_payment_error['message'] ?? null]
            : null;

        $this->events->record('invoice.payment_requested', $invoice, [], [
            'hosted_invoice_url' => $invoice->getAttribute('hosted_invoice_url'),
            'payment_request' => [
                'attempt' => $attempt,
                'phase' => $incomplete ? 'incomplete' : ($dunning ? 'dunning' : 'grace'),
                'requested_at' => $now->getTimestamp(),
                'next_request_at' => $next?->getTimestamp(),
                'deadline_at' => $deadline->getTimestamp(),
                'access_cutoff_at' => $invoice->access_cutoff_at?->getTimestamp(),
                'dunning_policy' => $settings->getAttributes()['dunning_policy'] ?? null,
                'retryable' => ! in_array($lastError['code'] ?? null, self::HARD_DECLINES, true),
                'last_payment_error' => $lastError,
                'amount_due' => $invoice->amount_due,
                'amount_remaining' => $invoice->amount_remaining,
                'currency' => $invoice->currency,
                'dedupe_key' => "{$invoice->id}:{$attempt}",
            ],
        ]);
    }

    /**
     * Lock the subscription before its invoice everywhere (the engine does too) so two workers never deadlock.
     * Use the rows returned here: a plain re-read in the same transaction can return a pre-lock snapshot on MySQL.
     *
     * @return array{0: ?Subscription, 1: ?Invoice}
     */
    private function lockPair(string $invoiceId, ?string $subscriptionId): array
    {
        $subscription = $subscriptionId ? Subscription::query()->lockForUpdate()->find($subscriptionId) : null;

        return [$subscription, Invoice::query()->lockForUpdate()->find($invoiceId)];
    }
}
