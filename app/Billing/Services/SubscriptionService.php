<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\ProrationBehavior;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Patch;
use App\Billing\Support\Period;
use App\Billing\Support\QuoteTerms;
use App\Http\Resources\SubscriptionResource;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLineItem;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\SubscriptionSchedule;
use App\Models\SubscriptionSchedulePhase;
use App\Models\TaxRate;
use App\Models\UsageRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    private const MAX_ITEMS = 20;

    private const MAX_OPEN_PER_CUSTOMER = 500;

    private const MAX_TRIAL_DAYS = 730;

    /** Keys an `incomplete` subscription may still change. */
    private const INCOMPLETE_EDITABLE = ['metadata', 'description', 'default_payment_method', 'cancellation_details', 'dunning_policy'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly EventRecorder $events,
        private readonly ProrationService $prorations,
        private readonly DiscountService $discounts,
    ) {}

    /**
     * @param  list<array{price: string, quantity?: int|null, tax_rates?: list<string>, metadata?: array<string, string>}>  $items
     * @param  array<string, mixed>  $options  collection_method, days_until_due, payment_behavior (default_incomplete|allow_incomplete),
     *                                         proration_behavior (create_prorations|none), billing_cycle_anchor, backdate_start_date,
     *                                         cancel_at, cancel_at_period_end, trial_end ("now"|ts), trial_period_days, trial_settings,
     *                                         default_payment_method, default_tax_rates, description, coupon, promotion_code,
     *                                         discounts, add_invoice_items, pause_collection, metadata
     *
     * default_incomplete: charge_automatically subscriptions stay "incomplete" until the first invoice is paid and expire
     * after BillingSettings incomplete_expiry_hours. allow_incomplete and send_invoice are active immediately.
     */
    public function create(Customer $customer, array $items, array $options = []): Subscription
    {
        $now = CarbonImmutable::now();
        $this->assertCapacity($customer);

        $lines = $this->resolveNewItems($items);
        $reference = $lines[0]['price'];
        // The customer's currency wins, then the requested one; prices bill in it through their currency_options.
        $currency = strtolower((string) ($options['currency'] ?? $customer->currency ?? $reference->currency));
        $this->assertCurrency($customer, $currency);

        foreach ($lines as $line) {
            $line['price']->assertCurrency($currency, 'items');
        }

        $automaticTax = (bool) ($options['automatic_tax']['enabled'] ?? false);
        $automaticTax && app(AutomaticTaxService::class)->assertLocation($customer);

        $method = CollectionMethod::from($options['collection_method'] ?? CollectionMethod::ChargeAutomatically->value);
        $behavior = $options['payment_behavior'] ?? 'default_incomplete';
        $this->assertPaymentBehavior($behavior, ['default_incomplete', 'allow_incomplete']);
        $proration = $options['proration_behavior'] ?? ProrationBehavior::CreateProrations->value;

        if (! in_array($proration, ['create_prorations', 'none'], true)) {
            throw new BillingException('proration_behavior always_invoice is not supported on create.', param: 'proration_behavior', errorCode: 'parameter_unsupported');
        }

        if ($method === CollectionMethod::ChargeAutomatically && isset($options['days_until_due'])) {
            throw BillingException::invalid('days_until_due is only valid with collection_method=send_invoice.', 'days_until_due');
        }

        $daysUntilDue = $method === CollectionMethod::SendInvoice
            ? (int) ($options['days_until_due'] ?? config('billing.default_days_until_due'))
            : null;

        [$interval, $count] = [$reference->recurring_interval, $reference->recurring_interval_count];
        $trialEnd = $this->createTrialEnd($options, $now);
        $backdate = isset($options['backdate_start_date']) ? CarbonImmutable::createFromTimestampUTC((int) $options['backdate_start_date']) : null;
        $anchorOption = isset($options['billing_cycle_anchor']) ? CarbonImmutable::createFromTimestampUTC((int) $options['billing_cycle_anchor']) : null;

        $anchorConfig = $this->anchorConfig($options['billing_cycle_anchor_config'] ?? null, $interval, (bool) $anchorOption, (bool) $backdate);

        if ($backdate && ($backdate->greaterThanOrEqualTo($now) || $trialEnd || $anchorOption)) {
            throw BillingException::invalid('backdate_start_date must be in the past and cannot be combined with a trial or billing_cycle_anchor.', 'backdate_start_date');
        }

        if ($anchorOption && ! $trialEnd && ($anchorOption->lessThanOrEqualTo($now) || $anchorOption->greaterThan($interval->add($now, $count)))) {
            throw BillingException::invalid('billing_cycle_anchor must be in the future and at most one billing interval away.', 'billing_cycle_anchor');
        }

        if ($anchorOption && $trialEnd && $anchorOption->lessThan($trialEnd)) {
            throw BillingException::invalid('billing_cycle_anchor cannot be before the end of the trial.', 'billing_cycle_anchor');
        }

        if ($anchorConfig) {
            $anchorOption = $this->nextConfiguredAnchor($anchorConfig, $trialEnd ?? $now, $interval);
        }

        $start = $backdate ?? $now;
        $anchor = $anchorOption ?? $trialEnd ?? $start;
        $period = match (true) {
            $trialEnd !== null => new Period($now, $trialEnd),
            $anchorOption !== null => new Period($now, $anchorOption),
            default => $this->periodContaining($anchor, $now, $interval, $count),
        };

        [$cancelAt, $cancelAtPeriodEnd] = $this->createCancellation($options, $now, $period);
        $pause = $this->pauseAttributes($options['pause_collection'] ?? null, $now);
        $taxRates = $this->taxRateIds($options['default_tax_rates'] ?? []);
        $status = match (true) {
            $trialEnd !== null => SubscriptionStatus::Trialing,
            $method === CollectionMethod::SendInvoice, $behavior === 'allow_incomplete' => SubscriptionStatus::Active,
            default => SubscriptionStatus::Incomplete,
        };

        $invoice = null;

        $subscription = DB::transaction(function () use (
            $customer, $lines, $currency, $method, $daysUntilDue, $now, $start, $anchor, $anchorOption, $anchorConfig, $backdate, $trialEnd, $period,
            $cancelAt, $cancelAtPeriodEnd, $pause, $taxRates, $status, $proration, $options, $interval, $count, &$invoice, $automaticTax,
        ): Subscription {
            if (! $customer->currency) {
                $customer->update(['currency' => $currency]);
            }

            $subscription = Subscription::create([
                'customer_id' => $customer->id,
                'status' => $status,
                'collection_method' => $method,
                'days_until_due' => $daysUntilDue,
                'currency' => $currency,
                'start_date' => $start,
                'billing_cycle_anchor' => $anchor,
                'billing_cycle_anchor_config' => $anchorConfig,
                'current_period_start' => $period->start,
                'current_period_end' => $period->end,
                'trial_start' => $trialEnd ? $now : null,
                'trial_end' => $trialEnd,
                'trial_settings' => $this->trialSettings($options['trial_settings'] ?? null),
                'cancel_at' => $cancelAt,
                'cancel_at_period_end' => $cancelAtPeriodEnd,
                'canceled_at' => $cancelAt ? $now : null,
                'default_payment_method' => $options['default_payment_method'] ?? null,
                'default_tax_rates' => $taxRates ?: null,
                'automatic_tax_enabled' => $automaticTax,
                'description' => $options['description'] ?? null,
                'dunning_policy' => $options['dunning_policy'] ?? null,
                'metadata' => $options['metadata'] ?? null,
                'billing_thresholds' => BillingThresholdService::normalize($options['billing_thresholds'] ?? null),
                'incomplete_expires_at' => null,
                'schedule_id' => $options['schedule_id'] ?? null,
            ] + $pause);

            $created = [];

            foreach ($lines as $line) {
                $created[] = [$subscription->items()->create([
                    'price_id' => $line['price']->id,
                    'quantity' => $line['quantity'],
                    'tax_rates' => $line['tax_rates'] ?: null,
                    'metadata' => $line['metadata'] ?: null,
                ]), $line['discounts']];
            }

            $subscription->load('items.price.product');

            foreach ($created as [$item, $entries]) {
                if ($entries) {
                    $this->replaceItemDiscounts($subscription, $item, $entries);
                }
            }

            $oneTime = $this->addInvoiceItems($subscription, $options['add_invoice_items'] ?? []);
            $this->applyDiscounts($subscription, $customer, $options, ($trialEnd ? 0 : $this->licensedTotal($subscription)) + $oneTime);

            $event = $this->events->record('customer.subscription.created', $subscription);

            $invoice = $this->firstInvoice($subscription, $now, $period, $trialEnd, $anchorOption, $backdate, $proration, $interval, $count);

            if ($invoice) {
                $subscription->update(['latest_invoice_id' => $invoice->id]);
                $this->events->amend($event, ['latest_invoice' => $invoice->id]);

                // An invoice settled at finalization (free price, full discount, customer balance) was not the
                // latest invoice of the subscription yet, so paying it could not activate the subscription.
                if ($invoice->refresh()->status === InvoiceStatus::Paid) {
                    $this->lifecycle->recover($subscription);
                }
            }

            $subscription->refresh();

            if (! $invoice && $subscription->status === SubscriptionStatus::Incomplete) {
                $this->lifecycle->transition($subscription, SubscriptionStatus::Active);
            }

            if ($subscription->status === SubscriptionStatus::Incomplete) {
                $subscription->update(['incomplete_expires_at' => $now->addHours((int) BillingSettings::current()->incomplete_expiry_hours)]);
            }

            return $subscription;
        });

        $this->requestPayment($invoice);

        return $subscription->refresh();
    }

    /**
     * Subscription update. Keys are only applied when present; null clears nullable settings.
     *
     * @param  array<string, mixed>  $params  see create(), plus items (id/deleted diffs), proration_date, billing_cycle_anchor now|unchanged
     */
    public function update(Subscription $subscription, array $params): Subscription
    {
        if (($params['payment_behavior'] ?? null) === 'pending_if_incomplete') {
            // Held back until its invoice is paid; with nothing to pay it applies right away like any update.
            if ($pending = app(PendingUpdateService::class)->request($subscription, $params)) {
                return $pending;
            }

            $params['payment_behavior'] = 'allow_incomplete';
        }

        $invoice = null;
        $suppressRequest = false;

        DB::transaction(function () use ($subscription, $params, &$invoice, &$suppressRequest): void {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $this->assertUpdatable($subscription, $params);
            $subscription->load('items.price.product');

            // A new items or trial change supersedes a pending one.
            if (isset($params['items']) || array_key_exists('trial_end', $params)) {
                app(PendingUpdateService::class)->discard($subscription);
            }

            $paymentBehavior = $params['payment_behavior'] ?? 'allow_incomplete';
            $this->assertPaymentBehavior($paymentBehavior, ['allow_incomplete', 'default_incomplete']);
            $suppressRequest = $paymentBehavior === 'default_incomplete';

            // A paid pending trial end starts its period when it was requested (the time its invoice covers).
            $now = isset($params['_now']) ? CarbonImmutable::createFromTimestampUTC((int) $params['_now']) : CarbonImmutable::now();
            $behavior = ProrationBehavior::tryFrom($params['proration_behavior'] ?? 'create_prorations')
                ?? throw BillingException::invalid('Invalid proration_behavior.', 'proration_behavior');
            $inTrial = $subscription->status === SubscriptionStatus::Trialing;
            $paused = $subscription->status === SubscriptionStatus::Paused;
            $prorating = $behavior !== ProrationBehavior::None && ! $inTrial && ! $paused;
            $at = $prorating ? $this->prorations->date($subscription, isset($params['proration_date']) ? (int) $params['proration_date'] : null) : $now;

            $before = $this->snapshot($subscription);
            $oldPeriod = new Period($subscription->current_period_start, $subscription->current_period_end);
            $oldInterval = $subscription->interval();
            $oldLines = $this->lines($subscription);
            // The credit is for what was billed, so it uses the discounts in force before this update changes them.
            $oldAmounts = $prorating ? $this->prorations->discountedAmounts($subscription, $oldLines) : null;
            $attributes = $this->plainAttributes($subscription, $params);

            if (array_key_exists('coupon', $params) || array_key_exists('promotion_code', $params) || array_key_exists('discounts', $params)) {
                $this->replaceDiscounts($subscription, $params);
            }

            if (isset($params['items'])) {
                $this->applyItems($subscription, $params['items']);
            }

            $this->addInvoiceItems($subscription, $params['add_invoice_items'] ?? []);

            $newInterval = $subscription->interval();
            $intervalChanged = $newInterval[0] !== $oldInterval[0] || $newInterval[1] !== $oldInterval[1];
            $newLines = $this->lines($subscription);
            $anchorNow = $this->wantsAnchorNow($params, $inTrial);
            $newStatus = null;
            $draft = null;
            // Moving from all-zero-amount to paid resets the anchor and invoices now (see docs/specs/subscriptions-schedules.md 5.2).
            $freeToPaid = isset($params['items']) && $this->isFree($oldLines, $subscription->currency) && ! $this->isFree($newLines, $subscription->currency);
            $reset = ($anchorNow || $intervalChanged || $freeToPaid) && ! $inTrial && ! $paused;

            if (array_key_exists('trial_end', $params)) {
                [$trialAttributes, $newStatus, $draft] = $this->updateTrial($subscription, $params['trial_end'], $now, $behavior, $oldLines, $at, $oldPeriod, $oldAmounts);
                $attributes = $trialAttributes + $attributes;
                $reset = false;
            }

            if ($reset) {
                if ($prorating) {
                    $this->prorations->creditRemaining($subscription, $oldLines, $at, amounts: $oldAmounts);
                }

                $next = new Period($now, $newInterval[0]->add($now, $newInterval[1]));
                $attributes += ['billing_cycle_anchor' => $now, 'billing_cycle_anchor_config' => null, 'current_period_start' => $next->start, 'current_period_end' => $next->end];
                // Usage up to now: the new period starts now, and an event stamped after it belongs there.
                $draft = ['advance' => $next, 'arrears' => new Period($oldPeriod->start, $now->max($oldPeriod->start))];
            } elseif ($prorating && ! isset($trialAttributes)) {
                $this->prorations->changes($subscription, $oldLines, $newLines, $at, oldAmounts: $oldAmounts);
            }

            // A pending update that was paid for already carries the invoice of what the update would bill.
            if ($params['_invoiced'] ?? false) {
                $draft = null;
            }

            $structural = isset($params['items']) || $reset || array_key_exists('trial_end', $params);
            $period = new Period($attributes['current_period_start'] ?? $subscription->current_period_start, $attributes['current_period_end'] ?? $subscription->current_period_end);
            $attributes += $this->cancellationAttributes($subscription, $params, $now, $prorating, $newLines, $period, $structural);

            $subscription->update($attributes);
            $previous = Patch::previous($before, $this->snapshot($subscription));
            unset($previous['status']);

            if ($newStatus && $newStatus !== $subscription->status) {
                $this->lifecycle->transition($subscription, $newStatus, [], $previous);
            } elseif ($previous !== []) {
                $this->events->record('customer.subscription.updated', $subscription, $previous);
            }

            if (array_key_exists('pause_collection_behavior', $attributes)) {
                $this->lifecycle->syncCollectionFreeze($subscription);
                $this->lifecycle->releaseHeldInvoices($subscription);
            }

            $wantsInvoice = $draft !== null || ($behavior === ProrationBehavior::AlwaysInvoice && $this->invoices->hasPendingItems($subscription));

            if ($wantsInvoice && ! $paused) {
                $subscription->unsetRelation('items')->load('items.price.product');
                $invoice = $this->invoices->finalizeForSubscription($subscription, $this->invoices->draftForSubscription(
                    $subscription,
                    BillingReason::SubscriptionUpdate,
                    advance: $draft['advance'] ?? null,
                    arrears: $draft['arrears'] ?? null,
                    trial: $draft['trial'] ?? false,
                ));
                $subscription->update(['latest_invoice_id' => $invoice->id]);
            }
        });

        if (! $suppressRequest) {
            $this->requestPayment($invoice);
        }

        return $subscription->refresh();
    }

    /**
     * @param  bool  $invoiceNow  bill unbilled usage and pending prorations in a final invoice
     * @param  bool  $prorate  credit the unused part of the current period (on the final invoice, or the customer's next one)
     * @param  array{comment?: ?string, feedback?: ?string}|null  $details
     */
    public function cancel(Subscription $subscription, bool $atPeriodEnd = false, bool $invoiceNow = false, bool $prorate = false, ?array $details = null): Subscription
    {
        $this->assertNotEnded($subscription);

        if ($atPeriodEnd) {
            return $this->update($subscription, array_filter(['cancel_at_period_end' => true, 'cancellation_details' => $details]));
        }

        $invoice = null;

        DB::transaction(function () use ($subscription, $invoiceNow, $prorate, $details, &$invoice): void {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $this->assertNotEnded($subscription);
            $subscription->load('items.price.product');
            $now = CarbonImmutable::now();
            $period = new Period($subscription->current_period_start, $subscription->current_period_end);
            $live = in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid], true);
            $paused = $subscription->status === SubscriptionStatus::Paused;
            // A paused subscription was credited at pause and bills no usage after it.
            $until = $paused ? $now->min($subscription->paused_at ?? $now)->max($period->start) : $now;

            if ($prorate && $live) {
                $this->prorations->creditRemaining($subscription, $this->lines($subscription), $this->prorations->date($subscription, null));
            }

            // A renewal draft waiting for late meter events was issued at the period boundary; it bills the ended period.
            $subscription->invoices()->where('status', InvoiceStatus::Draft)->where('billing_reason', BillingReason::SubscriptionCycle)
                ->where('auto_advance', true)->whereNotNull('automatically_finalizes_at')->get()
                ->each(fn (Invoice $renewal) => $this->invoices->finalizeForSubscription($subscription, $renewal));

            if ($invoiceNow && $subscription->status !== SubscriptionStatus::Incomplete && $this->hasBillableFinalItems($subscription, $period, $until)) {
                $invoice = $this->invoices->finalizeForSubscription($subscription, $this->invoices->draftForSubscription(
                    $subscription,
                    BillingReason::SubscriptionUpdate,
                    arrears: $subscription->status === SubscriptionStatus::Trialing ? null : new Period($period->start, $until),
                ));
                $subscription->update(['latest_invoice_id' => $invoice->id]);
            }

            // Without invoice_now a prorated cancel leaves its pending prorations for the customer's next invoice;
            // other pending items (merchant-created, add_invoice_items) are always left for it, as in Stripe.
            $keep = $prorate && ($live || $paused);
            InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->get()->each(function (InvoiceItem $item) use ($keep, $subscription): void {
                if ($keep || ! $item->proration) {
                    $item->update(['subscription_id' => null]);
                    $this->events->record('invoiceitem.updated', $item, ['subscription' => $subscription->id]);

                    return;
                }

                $this->events->record('invoiceitem.deleted', $item);
                $item->delete();
            });
            Invoice::query()->where('subscription_id', $subscription->id)->where('status', InvoiceStatus::Draft)
                ->when($invoice, fn ($q) => $q->whereKeyNot($invoice->id))->get()->each(function (Invoice $draft): void {
                    $this->events->record('invoice.deleted', $draft);
                    $draft->delete();
                });

            if ($subscription->latest_invoice_id && ! Invoice::query()->whereKey($subscription->latest_invoice_id)->exists()) {
                $subscription->update(['latest_invoice_id' => $subscription->invoices()->latest()->value('id')]);
            }

            $this->discounts->endForSubscription($subscription);

            $subscription->update([
                'canceled_at' => $now,
                'cancellation_details' => ['reason' => 'cancellation_requested', 'comment' => $details['comment'] ?? null, 'feedback' => $details['feedback'] ?? null],
            ]);
            $this->lifecycle->end($subscription, $now, keepCollecting: $invoice?->id);
        });

        $this->requestPayment($invoice);

        return $subscription->refresh();
    }

    /**
     * Undo a scheduled cancellation.
     */
    public function reactivate(Subscription $subscription): Subscription
    {
        if (! $subscription->cancel_at_period_end && ! $subscription->cancel_at || $subscription->status->isTerminal()) {
            throw BillingException::state('Only subscriptions scheduled to cancel can be reactivated.');
        }

        return $this->update($subscription, ['cancel_at_period_end' => false]);
    }

    /**
     * Ends a pause. billing_cycle_anchor=now (default): a new period starts at this moment and is invoiced at once,
     * minus the pause credit. unchanged: the anchor stays and the stub up to the next boundary is prorated. A trial
     * paused midway gets its remaining trial time back. Frozen open invoices resume collection, shifted by the pause.
     *
     * @param  array{billing_cycle_anchor?: string, proration_behavior?: string}  $params
     */
    public function resume(Subscription $subscription, array $params = []): Subscription
    {
        $invoice = null;

        DB::transaction(function () use ($subscription, $params, &$invoice): void {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($subscription->status !== SubscriptionStatus::Paused) {
                throw new BillingException('Only paused subscriptions can be resumed.', errorCode: 'subscription_not_paused');
            }

            $subscription->load('items.price.product');
            $now = CarbonImmutable::now();
            $anchorNow = ($params['billing_cycle_anchor'] ?? 'now') === 'now';
            $prorate = ($params['proration_behavior'] ?? 'create_prorations') !== 'none';
            [$interval, $count] = $subscription->interval();
            $before = $this->snapshot($subscription);
            $oldPeriod = new Period($subscription->current_period_start, $subscription->current_period_end);
            $pausedSince = $subscription->paused_at?->min($now);
            $pausedAt = ($subscription->paused_at ?? $oldPeriod->end)->max($oldPeriod->start)->min($now);
            $trialLeft = $subscription->trial_end?->greaterThan($pausedAt) ? (int) $pausedAt->diffInSeconds($subscription->trial_end) : 0;
            // The paused period was invoiced in advance unless it was a trial.
            $billed = ! ($subscription->trial_end?->greaterThanOrEqualTo($oldPeriod->end) ?? false);
            $attributes = ['paused_at' => null, 'pause_resumes_at' => null, 'pause_proration_behavior' => null, 'upcoming_invoice_sent_at' => null];
            $stubFrom = null;

            if ($trialLeft > 0) {
                $period = new Period($now, $now->addSeconds($trialLeft));
                $attributes += ['trial_end' => $period->end, 'trial_will_end_sent_at' => null];

                if ($subscription->billing_cycle_anchor->equalTo($subscription->trial_end)) {
                    $attributes['billing_cycle_anchor'] = $period->end;
                }
            } elseif ($anchorNow) {
                $period = new Period($now, $interval->add($now, $count));
                $attributes += ['billing_cycle_anchor' => $now, 'billing_cycle_anchor_config' => null];
            } else {
                $period = new Period($now, $subscription->nextPeriodEnd($now));
                // Without a pause credit the paused period stays paid up to its end, so only time after it is charged.
                $covered = $billed && $subscription->pause_proration_behavior !== 'create_prorations' ? $oldPeriod->end->max($now) : $now;
                $stubFrom = $prorate && $covered->lessThan($period->end) ? $covered : null;
            }

            $subscription->update(['current_period_start' => $period->start, 'current_period_end' => $period->end] + $attributes);

            // Repeating coupons do not run down while paused.
            if ($pausedSince) {
                $seconds = (int) $pausedSince->diffInSeconds($now);
                Discount::query()->where('subscription_id', $subscription->id)->where('end', '>', $pausedSince)->get()
                    ->each(fn (Discount $discount) => $discount->update(['end' => $discount->end->addSeconds($seconds)]));
            }

            if ($stubFrom) {
                $this->prorations->stub($subscription, $this->lines($subscription), $stubFrom, new Period($interval->add($period->end, -$count), $period->end), $period);
            }

            if ($pausedSince && $subscription->schedule_id) {
                $this->shiftSchedule($subscription, $pausedSince, (int) $pausedSince->diffInSeconds($now));
            }

            // A scheduled cancellation follows the new period (cancel_at_period_end) or is re-credited against it (cancel_at).
            $rate = $trialLeft === 0 && ! $anchorNow ? new Period($interval->add($period->end, -$count), $period->end) : $period;
            $subscription->update($this->rescheduleCancellation($subscription, $prorate && $trialLeft === 0, $this->lines($subscription), $rate));

            if (! $subscription->isCollectionPaused()) {
                $this->lifecycle->thawCollection($subscription);
            }

            $previous = Patch::previous($before, $this->snapshot($subscription));
            unset($previous['status']);
            // An invoice already overdue before the pause still counts: the subscription resumes past_due (or unpaid).
            $status = match (true) {
                $trialLeft > 0 => SubscriptionStatus::Trialing,
                $this->lifecycle->hasOverdueInvoices($subscription) => $this->lifecycle->overdueStatus($subscription),
                default => SubscriptionStatus::Active,
            };
            $this->lifecycle->transition($subscription, $status, [], $previous);
            $this->events->record('customer.subscription.resumed', $subscription);
            $unpaid = $status === SubscriptionStatus::Unpaid;

            if ($unpaid) {
                $this->lifecycle->holdCollection($subscription);
            }

            if ($trialLeft > 0) {
                return;
            }

            // Metered usage is billed up to the pause; usage reported while paused is never billed.
            $arrears = $billed && $pausedAt->greaterThan($oldPeriod->start) ? new Period($oldPeriod->start, $pausedAt) : null;
            $usage = $arrears && $subscription->items->contains(fn (SubscriptionItem $i) => $i->price->isMetered() && $i->usageBetween($arrears->start, $arrears->end) > 0);

            if ($anchorNow || $usage || $this->invoices->hasPendingItems($subscription)) {
                $draft = $this->invoices->draftForSubscription($subscription, BillingReason::SubscriptionUpdate, advance: $anchorNow ? $period : null, arrears: $arrears);
                $invoice = $unpaid ? $this->invoices->hold($draft) : $this->invoices->finalizeForSubscription($subscription, $draft);
                $subscription->update(['latest_invoice_id' => $invoice->id]);
            }
        });

        $this->requestPayment($invoice);

        return $subscription->refresh();
    }

    /** Phases still running at the pause move by the paused time, so none of their time is lost. */
    private function shiftSchedule(Subscription $subscription, CarbonImmutable $since, int $seconds): void
    {
        $schedule = SubscriptionSchedule::query()->whereKey($subscription->schedule_id)->where('status', SubscriptionSchedule::ACTIVE)->first();

        if (! $schedule) {
            return;
        }

        $current = $schedule->currentPhase();
        $previous = $current ? ['current_phase' => ['start_date' => $current->start_date->getTimestamp(), 'end_date' => $current->end_date->getTimestamp()]] : [];

        $schedule->phases->filter(fn (SubscriptionSchedulePhase $phase) => $phase->end_date->greaterThan($since))
            ->each(fn (SubscriptionSchedulePhase $phase) => $phase->update([
                'start_date' => $phase->start_date->greaterThan($since) ? $phase->start_date->addSeconds($seconds) : $phase->start_date,
                'end_date' => $phase->end_date->addSeconds($seconds),
            ]));

        $schedule->unsetRelation('phases');
        app(SchedulePhaseApplier::class)->syncCancelDate($schedule, $subscription);
        $this->events->record('subscription_schedule.updated', $schedule->refresh(), $previous);
    }

    /** The engine's scheduled resume (pause resumes_at). */
    public function resumeScheduled(string $id): void
    {
        $subscription = Subscription::query()->find($id);

        if ($subscription?->status === SubscriptionStatus::Paused && $subscription->pause_resumes_at?->lessThanOrEqualTo(now())) {
            $this->resume($subscription);
        }
    }

    /**
     * Full freeze until resume(): no renewals, invoices, schedule steps, trial or upcoming notices, and no collection
     * on its open invoices. The unused rest of the paid period becomes a pending credit for the first invoice after
     * resume (proration_behavior=none skips it).
     *
     * @param  array{proration_behavior?: string, resumes_at?: int|string}  $params
     */
    public function pause(Subscription $subscription, array $params = []): Subscription
    {
        DB::transaction(function () use ($subscription, $params): void {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
                throw new BillingException('Only active or trialing subscriptions can be paused; this one is :status.', status: 409, errorCode: 'subscription_not_pausable', replace: ['status' => $subscription->status->value]);
            }

            $now = CarbonImmutable::now();
            $behavior = $params['proration_behavior'] ?? 'create_prorations';

            if (! in_array($behavior, ['create_prorations', 'none'], true)) {
                throw BillingException::invalid('proration_behavior must be create_prorations or none.', 'proration_behavior');
            }

            $resumesAt = isset($params['resumes_at']) ? CarbonImmutable::createFromTimestampUTC((int) $params['resumes_at']) : null;

            if ($resumesAt && $resumesAt->lessThanOrEqualTo($now)) {
                throw BillingException::invalid('resumes_at must be in the future.', 'resumes_at');
            }

            if ($behavior === 'create_prorations' && ($credit = $this->pauseCreditLines($subscription, $now)) !== null) {
                // The pause credit covers everything after now, including a cancel_at credit's span; resume recomputes that one.
                $this->purgeCancelCredits($subscription);
                $this->prorations->creditRemaining($subscription, $credit['lines'], $now, ['source' => 'pause'], $credit['period']);
            }

            $this->lifecycle->transition($subscription, SubscriptionStatus::Paused, [
                'paused_at' => $now, 'pause_resumes_at' => $resumesAt, 'pause_proration_behavior' => $behavior,
            ]);
            $subscription->items->each(fn (SubscriptionItem $item) => app(UsageAggregator::class)->handOver($item, $now));
            $this->lifecycle->syncCollectionFreeze($subscription);
            $this->events->record('customer.subscription.paused', $subscription);
        });

        return $subscription->refresh();
    }

    /** What pausing now would credit (minor units, positive), for the dashboard's confirmation. */
    public function pauseCredit(Subscription $subscription): int
    {
        $now = CarbonImmutable::now();
        $credit = $this->pauseCreditLines($subscription, $now);

        if ($credit === null) {
            return 0;
        }

        $amounts = $this->prorations->discountedAmounts($subscription, $credit['lines']);
        $full = (int) collect(array_keys($credit['lines']))->sum(fn (string $key) => $this->prorations->share($amounts[$key], $credit['period'], $now));

        // The pause credit replaces a cancel_at credit: a pending one is dropped, an invoiced one is reversed on the
        // same first invoice after resume, so only the difference is still to be credited.
        return max(0, $full + (int) $this->invoicedCancelCredits($subscription)->sum('amount'));
    }

    /**
     * Licensed lines whose current period was actually invoiced (a positive line or pending proration ending at the
     * period end), and the period whose per-second rate applies (the full interval for a stub period).
     *
     * @return array{lines: array<string, array<string, mixed>>, period: Period}|null
     */
    private function pauseCreditLines(Subscription $subscription, CarbonImmutable $now): ?array
    {
        $end = $subscription->current_period_end;

        if ($subscription->status !== SubscriptionStatus::Active || $end->lessThanOrEqualTo($now)
            || ($subscription->trial_end?->greaterThanOrEqualTo($end) ?? false)) {
            return null;
        }

        $subscription->loadMissing('items.price.product');
        $itemIds = $subscription->items->reject(fn (SubscriptionItem $i) => $i->price->isMetered())->pluck('id');
        $notVoid = fn ($q) => $q->where('subscription_id', $subscription->id)->where('status', '!=', InvoiceStatus::Void);

        $billed = InvoiceLineItem::query()->whereIn('subscription_item_id', $itemIds)->where('period_end', $end)->where('amount', '>', 0)
            ->whereHas('invoice', $notVoid)->pluck('subscription_item_id')
            ->merge(InvoiceItem::query()->where('subscription_id', $subscription->id)->whereIn('subscription_item_id', $itemIds)
                ->where('period_end', $end)->where('amount', '>', 0)
                ->where(fn ($q) => $q->whereNull('invoice_id')->orWhereHas('invoice', $notVoid))->pluck('subscription_item_id'));

        $lines = array_intersect_key($this->lines($subscription), array_flip($billed->unique()->all()));

        if ($lines === []) {
            return null;
        }

        $current = new Period($subscription->current_period_start, $end);

        return ['lines' => $lines, 'period' => $this->invoices->stubOf($subscription, $current) ?? $current];
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return array{day_of_month: int, month: ?int, hour: int, minute: int, second: int}|null
     */
    private function anchorConfig(?array $config, RecurringInterval $interval, bool $hasAnchor, bool $hasBackdate): ?array
    {
        if ($config === null) {
            return null;
        }

        if ($hasAnchor) {
            throw BillingException::invalid('billing_cycle_anchor_config cannot be combined with billing_cycle_anchor.', 'billing_cycle_anchor_config');
        }

        if ($hasBackdate) {
            throw BillingException::invalid('billing_cycle_anchor_config cannot be combined with backdate_start_date.', 'billing_cycle_anchor_config');
        }

        if (! in_array($interval, [RecurringInterval::Month, RecurringInterval::Year], true)) {
            throw BillingException::invalid('billing_cycle_anchor_config requires a monthly or yearly price.', 'billing_cycle_anchor_config');
        }

        if (isset($config['month']) && $interval !== RecurringInterval::Year) {
            throw BillingException::invalid('billing_cycle_anchor_config[month] is only valid for yearly prices.', 'billing_cycle_anchor_config[month]');
        }

        return [
            'day_of_month' => (int) $config['day_of_month'],
            'month' => isset($config['month']) ? (int) $config['month'] : null,
            'hour' => (int) ($config['hour'] ?? 0),
            'minute' => (int) ($config['minute'] ?? 0),
            'second' => (int) ($config['second'] ?? 0),
        ];
    }

    /** The first configured day/time strictly after $after (UTC); days past the end of a month use its last day. */
    private function nextConfiguredAnchor(array $config, CarbonImmutable $after, RecurringInterval $interval): CarbonImmutable
    {
        $monthly = $interval === RecurringInterval::Month;
        $candidate = $after->utc()->startOfMonth();

        if (! $monthly) {
            $candidate = $candidate->setMonth($config['month'] ?? $after->utc()->month);
        }

        for ($i = 0; $i < 2; $i++) {
            $at = $candidate->setDate($candidate->year, $candidate->month, min($config['day_of_month'], $candidate->daysInMonth))
                ->setTime($config['hour'], $config['minute'], $config['second']);

            if ($at->greaterThan($after)) {
                return $at;
            }

            $candidate = $monthly ? $candidate->addMonthNoOverflow() : $candidate->addYearNoOverflow();
        }

        throw BillingException::invalid('Could not compute billing_cycle_anchor_config.', 'billing_cycle_anchor_config');
    }

    public function recordUsage(SubscriptionItem $item, int $quantity, ?CarbonImmutable $timestamp, string $action, ?string $idempotencyKey): UsageRecord
    {
        if ($idempotencyKey && $existing = UsageRecord::query()->where('idempotency_key', $idempotencyKey)->first()) {
            return $existing;
        }

        $subscription = $item->subscription;

        if (! $item->price->isMetered()) {
            throw BillingException::invalid('Usage can only be reported for metered prices.');
        }

        if ($subscription->status === SubscriptionStatus::Paused) {
            throw BillingException::state('The subscription is paused; usage is not accepted until it is resumed.');
        }

        if (! in_array($subscription->status, SubscriptionStatus::billable(), true)) {
            throw BillingException::state('Usage can only be reported for live subscriptions.');
        }

        $timestamp ??= CarbonImmutable::now();

        if ($timestamp->lessThan($subscription->current_period_start) || $timestamp->greaterThan(now()->addMinutes(5))) {
            throw BillingException::invalid('The usage timestamp must fall within the current billing period.', 'timestamp');
        }

        return $item->usageRecords()->create([
            'quantity' => $quantity,
            'action' => $action,
            'timestamp' => $timestamp,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function firstInvoice(
        Subscription $subscription,
        CarbonImmutable $now,
        Period $period,
        ?CarbonImmutable $trialEnd,
        ?CarbonImmutable $anchorOption,
        ?CarbonImmutable $backdate,
        string $proration,
        RecurringInterval $interval,
        int $count,
    ): ?Invoice {
        $reason = BillingReason::SubscriptionCreate;
        $draft = null;

        if ($trialEnd) {
            $draft = $this->invoices->draftForSubscription($subscription, $reason, advance: $period, trial: true);
        } elseif ($anchorOption) {
            if ($proration === 'create_prorations') {
                $this->prorations->stub($subscription, $this->lines($subscription), $now, new Period($interval->add($anchorOption, -$count), $anchorOption), $period);
            }

            $draft = $this->invoices->hasPendingItems($subscription)
                ? $this->invoices->draftForSubscription($subscription, $reason, arrears: $period)
                : null;
        } else {
            if ($backdate && $proration === 'create_prorations') {
                $this->billElapsedPeriods($subscription, $backdate, $period->start, $interval, $count);
            }

            $draft = $this->invoices->draftForSubscription($subscription, $reason, advance: $period);
        }

        return $draft ? $this->invoices->finalize($draft) : null;
    }

    /** Backdated subscriptions owe every full period between the start date and the current one. */
    private function billElapsedPeriods(Subscription $subscription, CarbonImmutable $start, CarbonImmutable $currentStart, RecurringInterval $interval, int $count): void
    {
        for ($n = 0; ; $n++) {
            $from = $interval->add($start, $count * $n);
            $to = $interval->add($start, $count * ($n + 1));

            if ($from->greaterThanOrEqualTo($currentStart)) {
                return;
            }

            foreach ($subscription->items as $item) {
                if ($item->price->isMetered()) {
                    continue;
                }

                $amount = $item->price->amountForQuantity((int) $item->quantity, $subscription->currency);

                $this->createPendingItem([
                    'customer_id' => $subscription->customer_id,
                    'subscription_id' => $subscription->id,
                    'subscription_item_id' => $item->id,
                    'price_id' => $item->price_id,
                    'tax_rate_ids' => $item->tax_rates ?: null,
                    'description' => "{$item->quantity} × {$item->price->product->name}",
                    'quantity' => 1,
                    'unit_amount' => $amount,
                    'amount' => $amount,
                    'currency' => $subscription->currency,
                    'period_start' => $from,
                    'period_end' => $to,
                ]);
            }
        }
    }

    /**
     * @param  list<array{price: string, quantity?: int}>  $items
     * @return int the total added
     */
    private function addInvoiceItems(Subscription $subscription, array $items): int
    {
        $total = 0;

        if (count($items) > self::MAX_ITEMS) {
            throw BillingException::invalid('add_invoice_items accepts at most 20 entries.', 'add_invoice_items');
        }

        foreach ($items as $entry) {
            $price = $this->findPrice((string) ($entry['price'] ?? ''), 'add_invoice_items');

            $price->assertCurrency($subscription->currency, 'add_invoice_items');

            $quantity = (int) ($entry['quantity'] ?? 1);
            $amount = $price->amountForQuantity($quantity, $subscription->currency);

            $this->createPendingItem([
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'price_id' => $price->id,
                'tax_rate_ids' => $this->taxRateIds((array) ($entry['tax_rates'] ?? [])) ?: null,
                'description' => $quantity.' × '.(QuoteTerms::name($price->id) ?? $price->product->name),
                'quantity' => 1,
                'unit_amount' => $amount,
                'amount' => $amount,
                'currency' => $subscription->currency,
            ]);
            $total += $amount;
        }

        return $total;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function applyDiscounts(Subscription $subscription, Customer $customer, array $options, int $firstInvoiceSubtotal): void
    {
        // A new subscription has no discount to keep (reusing a customer's discount is not supported).
        if ($kept = collect((array) ($options['discounts'] ?? []))->pluck('discount')->filter()->first()) {
            throw BillingException::invalid('No such discount on this subscription: :id', 'discounts', replace: ['id' => $kept]);
        }

        foreach ($this->discountSources($options) as [$coupon, $promotionCode]) {
            $source = $this->discounts->resolve($coupon, $promotionCode);
            $this->discounts->redeem($source, $customer, $subscription, [
                'currency' => $subscription->currency,
                'first_invoice_subtotal' => $firstInvoiceSubtotal,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<array{0: ?string, 1: ?string}>
     */
    private function discountSources(array $options): array
    {
        $sources = [];

        if (! empty($options['coupon']) || ! empty($options['promotion_code'])) {
            $sources[] = [$options['coupon'] ?? null, $options['promotion_code'] ?? null];
        }

        foreach ((array) ($options['discounts'] ?? []) as $entry) {
            if (! empty($entry['discount'])) {
                continue;
            }

            $sources[] = [$entry['coupon'] ?? null, $entry['promotion_code'] ?? null];
        }

        return $sources;
    }

    /** @param  array<string, mixed>  $params */
    private function replaceDiscounts(Subscription $subscription, array $params): void
    {
        $sources = $this->discountSources($params);
        // discounts[][discount]=di_... keeps that existing discount instead of redeeming its coupon again.
        $keep = array_values(array_filter(array_column((array) ($params['discounts'] ?? []), 'discount')));
        $clearing = collect(['discounts', 'coupon', 'promotion_code'])
            ->contains(fn (string $key) => array_key_exists($key, $params) && in_array($params[$key], [null, '', []], true));

        if (! $sources && ! $keep && ! $clearing) {
            return;
        }

        $current = $subscription->discounts()->subscriptionLevel()->get();

        if ($unknown = array_diff($keep, $current->pluck('id')->all())) {
            throw BillingException::invalid('No such discount on this subscription: :id', 'discounts', replace: ['id' => reset($unknown)]);
        }

        // Resolve first so an unknown coupon fails before anything is ended.
        $resolved = array_map(fn (array $s) => $this->discounts->resolve($s[0], $s[1]), $sources);
        $current->reject(fn ($discount) => in_array($discount->id, $keep, true))->each(fn ($discount) => $this->discounts->end($discount));

        foreach ($resolved as $source) {
            $this->discounts->redeem($source, $subscription->customer, $subscription, ['currency' => $subscription->currency, 'first_invoice_subtotal' => $this->licensedTotal($subscription)]);
        }
    }

    /**
     * Replaces the item's discounts; empty clears. An entry {discount: di_...} keeps that discount of the item instead of
     * redeeming its coupon again; one that ended meanwhile (a pending update applied later) stays ended.
     *
     * @param  list<array{coupon?: ?string, promotion_code?: ?string, discount?: ?string}>  $entries
     */
    private function replaceItemDiscounts(Subscription $subscription, SubscriptionItem $item, array $entries): void
    {
        $keep = array_values(array_filter(array_column($entries, 'discount')));
        $known = $item->exists ? Discount::withTrashed()->where('subscription_item_id', $item->id)->pluck('id')->all() : [];

        if ($unknown = array_diff($keep, $known)) {
            throw BillingException::invalid('No such discount on this subscription item: :id', 'items', replace: ['id' => reset($unknown)]);
        }

        $resolved = array_map(fn (array $e) => $this->discounts->resolve($e['coupon'] ?? null, $e['promotion_code'] ?? null),
            array_values(array_filter($entries, fn (array $e) => empty($e['discount']))));

        $subscription->discounts()->where('subscription_item_id', $item->id)->whereNotIn('id', $keep)->get()->each(fn ($d) => $this->discounts->end($d));

        foreach ($resolved as $source) {
            $this->discounts->redeem($source, $subscription->customer, $subscription, [
                'currency' => $subscription->currency,
                'subscription_item_id' => $item->id,
            ]);
        }
    }

    /**
     * The items as an items update would leave them, validated like a real update; nothing is kept.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array{lines: array<string, array{price: Price, quantity: int}>, items: Collection<int, SubscriptionItem>}
     */
    public function simulateItems(Subscription $subscription, array $changes): array
    {
        DB::beginTransaction();

        try {
            $this->applyItems($subscription, $changes);

            return ['lines' => $this->lines($subscription), 'items' => $subscription->items];
        } finally {
            DB::rollBack();
            $subscription->unsetRelation('items')->load('items.price.product');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     */
    private function applyItems(Subscription $subscription, array $changes): void
    {
        $items = $subscription->items;
        $currency = $subscription->currency;
        $added = [];
        $removedMeters = [];

        foreach ($changes as $change) {
            $item = null;

            if (isset($change['id'])) {
                $item = $items->firstWhere('id', $change['id']) ?? throw BillingException::noSuch("No such subscription item: ':id'", 'items', replace: ['id' => $change['id']]);
            }

            if ($item && ($change['deleted'] ?? false)) {
                $this->removeItem($subscription, $item, (bool) ($change['clear_usage'] ?? false));

                if ($item->price->meter_id) {
                    $removedMeters[$item->price->meter_id] = CarbonImmutable::now();
                }

                $items = $items->reject(fn ($i) => $i->id === $item->id);

                continue;
            }

            $price = isset($change['price']) ? $this->findPrice((string) $change['price'], 'items') : $item?->price;

            if (! $price) {
                throw new BillingException('Each new item needs a price.', param: 'items', errorCode: 'parameter_missing');
            }

            $price->assertCurrency($currency, 'items');

            if ($item && $item->price->isMetered() !== $price->isMetered()) {
                throw BillingException::invalid('An item cannot switch between metered and licensed prices.', 'items');
            }

            if ($items->first(fn ($i) => $i->price_id === $price->id && $i->id !== $item?->id)) {
                throw BillingException::invalid('Price :id is already on this subscription.', 'items', replace: ['id' => $price->id]);
            }

            if ($price->isMetered() && isset($change['quantity'])) {
                throw BillingException::invalid('quantity cannot be set on metered prices.', 'items');
            }

            $quantity = $price->isMetered() ? null : (int) ($change['quantity'] ?? $item?->quantity ?? 1);
            $attributes = ['price_id' => $price->id, 'quantity' => $quantity];

            if (array_key_exists('tax_rates', $change)) {
                $attributes['tax_rates'] = $this->taxRateIds($change['tax_rates'] ?? []) ?: null;
            }

            if (array_key_exists('metadata', $change)) {
                $attributes['metadata'] = Patch::metadata($item?->metadata, $change['metadata']) ?: null;
            }

            if ($item) {
                $item->update($attributes);
            } else {
                if ($items->count() >= self::MAX_ITEMS) {
                    throw BillingException::invalid('A subscription can have at most 20 items.', 'items');
                }

                $item = $subscription->items()->create($attributes)->setRelation('price', $price);
                $items = $items->push($item);
                $added[] = $item;
            }

            if (array_key_exists('discounts', $change)) {
                $this->replaceItemDiscounts($subscription, $item, (array) $change['discounts']);
            }
        }

        // Usage up to the switch was settled with the removed item; the replacement starts counting afterwards.
        foreach ($added as $item) {
            if ($item->price->meter_id && isset($removedMeters[$item->price->meter_id])) {
                $item->update(['usage_from' => $removedMeters[$item->price->meter_id]]);
            }
        }

        $subscription->unsetRelation('items')->load('items.price.product');

        if ($subscription->items->isEmpty()) {
            throw BillingException::invalid('A subscription needs at least one item; cancel it instead.', 'items');
        }

        $reference = $subscription->items->first()->price;

        if ($subscription->items->contains(fn ($i) => ! $i->price->sameIntervalAs($reference))) {
            throw BillingException::invalid('All items of a subscription must share one billing interval.', 'items');
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function createPendingItem(array $attributes): InvoiceItem
    {
        $item = InvoiceItem::create($attributes)->refresh();
        $this->events->record('invoiceitem.created', $item);

        return $item;
    }

    private function removeItem(Subscription $subscription, SubscriptionItem $item, bool $clearUsage): void
    {
        if ($item->price->isMetered() && ! $clearUsage && $subscription->status !== SubscriptionStatus::Trialing) {
            $explained = app(UsageAggregator::class)->explain($item, $subscription->current_period_start, CarbonImmutable::now());
            $usage = $explained['quantity'];
            $amount = $usage > 0 ? $item->price->amountForQuantity($usage, $subscription->currency) : 0;

            if ($amount > 0) {
                $this->createPendingItem([
                    'customer_id' => $subscription->customer_id,
                    'subscription_id' => $subscription->id,
                    'price_id' => $item->price_id,
                    'tax_rate_ids' => $item->tax_rates ?: null,
                    'description' => "{$usage} × {$item->price->product->name} (usage)",
                    'quantity' => 1,
                    'unit_amount' => $amount,
                    'amount' => $amount,
                    'currency' => $subscription->currency,
                    'period_start' => $subscription->current_period_start,
                    'period_end' => CarbonImmutable::now(),
                    'usage' => $explained,
                ]);
            }
        }

        app(UsageAggregator::class)->handOver($item, CarbonImmutable::now());
        $item->delete();
    }

    /**
     * @param  'now'|int|string|null  $value
     * @param  array<string, array{price: Price, quantity: int}>  $oldLines
     * @return array{0: array<string, mixed>, 1: ?SubscriptionStatus, 2: ?array<string, mixed>} attributes, new status, invoice draft spec
     */
    private function updateTrial(Subscription $subscription, mixed $value, CarbonImmutable $now, ProrationBehavior $behavior, array $oldLines, CarbonImmutable $at, Period $oldPeriod, ?array $oldAmounts = null): array
    {
        $status = $subscription->status;

        if (! in_array($status, [SubscriptionStatus::Trialing, SubscriptionStatus::Active], true) && $value !== null) {
            throw BillingException::invalid('trial_end cannot be set on a :value subscription.', 'trial_end', replace: ['value' => $status->value]);
        }

        [$interval, $count] = $subscription->interval();

        if ($value === 'now') {
            if ($status !== SubscriptionStatus::Trialing) {
                throw BillingException::invalid('trial_end=now only applies to a subscription that is trialing.', 'trial_end');
            }

            $next = new Period($now, $interval->add($now, $count));

            return [[
                'trial_end' => $now, 'billing_cycle_anchor' => $now,
                'current_period_start' => $next->start, 'current_period_end' => $next->end,
                'trial_will_end_sent_at' => null,
            ], SubscriptionStatus::Active, ['advance' => $next]];
        }

        if ($value === null) {
            throw BillingException::invalid('trial_end cannot be cleared; use trial_end=now to end a trial.', 'trial_end');
        }

        $trialEnd = CarbonImmutable::createFromTimestampUTC((int) $value);

        if ($trialEnd->lessThanOrEqualTo($now) || $trialEnd->greaterThan($now->addYears(2))) {
            throw BillingException::invalid('trial_end must be in the future and at most two years away.', 'trial_end');
        }

        $attributes = [
            'trial_end' => $trialEnd, 'billing_cycle_anchor' => $trialEnd, 'current_period_end' => $trialEnd,
            'trial_will_end_sent_at' => null,
        ];

        if ($status === SubscriptionStatus::Trialing) {
            return [$attributes, null, null];
        }

        if ($behavior !== ProrationBehavior::None) {
            $this->prorations->creditRemaining($subscription, $oldLines, $at, amounts: $oldAmounts);
        }

        return [
            $attributes + ['trial_start' => $now, 'current_period_start' => $now],
            SubscriptionStatus::Trialing,
            ['advance' => new Period($now, $trialEnd), 'trial' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, array{price: Price, quantity: int}>  $lines
     * @param  Period  $period  the current period as it will be once this update is applied
     * @param  bool  $structural  items, period or trial changed, which invalidates what a scheduled cancellation was computed from
     * @return array<string, mixed>
     */
    private function cancellationAttributes(Subscription $subscription, array $params, CarbonImmutable $now, bool $prorating, array $lines, Period $period, bool $structural): array
    {
        $hasEnd = array_key_exists('cancel_at_period_end', $params);
        $hasAt = array_key_exists('cancel_at', $params);

        if (! $hasEnd && ! $hasAt) {
            return $structural ? $this->rescheduleCancellation($subscription, $prorating, $lines, $period) : [];
        }

        if ($hasEnd && $params['cancel_at_period_end'] && $hasAt && $params['cancel_at'] !== null) {
            throw BillingException::invalid('cancel_at and cancel_at_period_end cannot be combined.', 'cancel_at');
        }

        $details = $this->cancellationDetails($params);
        $clear = ['cancel_at' => null, 'cancel_at_period_end' => false, 'canceled_at' => null]
            + $this->cancellationDetails($params, canceling: false);
        $this->purgeCancelCredits($subscription);

        if ($hasEnd && $params['cancel_at_period_end']) {
            return [
                // A paused subscription's period may have ended during the pause: it then ends now, not in the past.
                'cancel_at' => $subscription->status === SubscriptionStatus::Paused ? $period->end->max($now) : $period->end,
                'cancel_at_period_end' => true,
                'canceled_at' => $subscription->canceled_at ?? $now,
            ] + $details;
        }

        if ($hasAt && $params['cancel_at'] !== null) {
            $cancelAt = $this->resolveCancelAt($params['cancel_at'], $period, $now);

            if ($prorating && $cancelAt->lessThan($period->end)) {
                $this->prorations->creditRemaining($subscription, $lines, $cancelAt, ['source' => 'cancel_at'], $period);
            }

            return ['cancel_at' => $cancelAt, 'cancel_at_period_end' => false, 'canceled_at' => $now] + $details;
        }

        return $clear;
    }

    /**
     * A scheduled cancellation survives an item, period or trial change: period-end cancellations follow the new
     * period end and a cancel_at credit is recomputed from the new lines.
     *
     * @param  array<string, array{price: Price, quantity: int}>  $lines
     * @return array<string, mixed>
     */
    private function rescheduleCancellation(Subscription $subscription, bool $prorating, array $lines, Period $period): array
    {
        if ($subscription->cancel_at_period_end) {
            return ['cancel_at' => $period->end];
        }

        if (! $subscription->cancel_at) {
            return [];
        }

        $this->purgeCancelCredits($subscription);

        if ($prorating && $subscription->cancel_at->greaterThan($period->start) && $subscription->cancel_at->lessThan($period->end)) {
            $this->prorations->creditRemaining($subscription, $lines, $subscription->cancel_at, ['source' => 'cancel_at'], $period);
        }

        return [];
    }

    /** @param  array<string, mixed>  $params */
    private function cancellationDetails(array $params, bool $canceling = true): array
    {
        $details = $params['cancellation_details'] ?? null;

        if (! $canceling && ! $details) {
            return ['cancellation_details' => null];
        }

        return [
            'cancellation_details' => ['reason' => $canceling ? 'cancellation_requested' : null, 'comment' => $details['comment'] ?? null, 'feedback' => $details['feedback'] ?? null],
        ];
    }

    /** Pending cancel_at credits are dropped; ones already invoiced are reversed by an opposite pending item. */
    private function purgeCancelCredits(Subscription $subscription): void
    {
        InvoiceItem::query()->where('subscription_id', $subscription->id)->where('metadata->source', 'cancel_at')
            ->whereNull('invoice_id')->get()->each(function (InvoiceItem $item): void {
                $this->events->record('invoiceitem.deleted', $item);
                $item->delete();
            });

        $this->invoicedCancelCredits($subscription)->each(function (InvoiceItem $item): void {
            $this->createPendingItem([
                'customer_id' => $item->customer_id,
                'subscription_id' => $item->subscription_id,
                'subscription_item_id' => $item->subscription_item_id,
                'price_id' => $item->price_id,
                'tax_rate_ids' => $item->tax_rate_ids,
                'description' => "Reversal of: {$item->description}",
                'quantity' => 1,
                'unit_amount' => -$item->amount,
                'amount' => -$item->amount,
                'currency' => $item->currency,
                'proration' => true,
                'discountable' => false,
                'period_start' => $item->period_start,
                'period_end' => $item->period_end,
                'metadata' => ['source' => 'cancel_at_reversal'],
            ]);

            $item->update(['metadata' => ['reversed' => true] + $item->metadata]);
        });
    }

    /** @return Collection<int, InvoiceItem> cancel_at credits on a live invoice, not reversed yet */
    private function invoicedCancelCredits(Subscription $subscription): Collection
    {
        return InvoiceItem::query()->where('subscription_id', $subscription->id)->where('metadata->source', 'cancel_at')
            ->whereNotNull('invoice_id')->with('invoice')->get()
            ->reject(fn (InvoiceItem $item) => ($item->metadata['reversed'] ?? false) || $item->invoice?->status === InvoiceStatus::Void)
            ->values();
    }

    private function resolveCancelAt(mixed $value, Period $period, CarbonImmutable $now): CarbonImmutable
    {
        if (in_array($value, ['min_period_end', 'max_period_end', 'max_billed_until'], true)) {
            return $period->end;
        }

        $at = CarbonImmutable::createFromTimestampUTC((int) $value);

        if ($at->lessThanOrEqualTo($now)) {
            throw BillingException::invalid('cancel_at must be in the future.', 'cancel_at');
        }

        return $at;
    }

    /**
     * Non-structural updates: copied as given, validated, merged.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function plainAttributes(Subscription $subscription, array $params): array
    {
        $attributes = [];

        foreach (['description', 'default_payment_method', 'dunning_policy'] as $key) {
            if (array_key_exists($key, $params)) {
                $attributes[$key] = $params[$key];
            }
        }

        if (array_key_exists('metadata', $params)) {
            $attributes['metadata'] = Patch::metadata($subscription->metadata, $params['metadata']) ?: null;
        }

        if (array_key_exists('default_tax_rates', $params)) {
            $attributes['default_tax_rates'] = $this->taxRateIds($params['default_tax_rates'] ?? []) ?: null;
        }

        if (isset($params['automatic_tax']['enabled'])) {
            $enabled = (bool) $params['automatic_tax']['enabled'];
            $enabled && app(AutomaticTaxService::class)->assertLocation($subscription->customer);
            $attributes['automatic_tax_enabled'] = $enabled;
        }

        if (array_key_exists('trial_settings', $params)) {
            $attributes['trial_settings'] = $this->trialSettings($params['trial_settings'], $subscription->trial_settings);
        }

        if (array_key_exists('billing_thresholds', $params)) {
            $attributes['billing_thresholds'] = BillingThresholdService::normalize($params['billing_thresholds']);
        }

        if (array_key_exists('pause_collection', $params)) {
            $attributes += $this->pauseAttributes($params['pause_collection'], CarbonImmutable::now());
        }

        if (array_key_exists('collection_method', $params) || array_key_exists('days_until_due', $params)) {
            $method = CollectionMethod::from($params['collection_method'] ?? $subscription->collection_method->value);
            $days = $params['days_until_due'] ?? $subscription->days_until_due;

            if ($method === CollectionMethod::SendInvoice) {
                $days ??= config('billing.default_days_until_due');
            } elseif (isset($params['days_until_due'])) {
                throw BillingException::invalid('days_until_due is only valid with collection_method=send_invoice.', 'days_until_due');
            }

            $attributes['collection_method'] = $method;
            $attributes['days_until_due'] = $method === CollectionMethod::SendInvoice ? (int) $days : null;
        }

        if (array_key_exists('cancellation_details', $params) && ! array_key_exists('cancel_at_period_end', $params) && ! array_key_exists('cancel_at', $params)) {
            $attributes += $this->cancellationDetails($params, canceling: $subscription->cancel_at !== null);
        }

        return $attributes;
    }

    /**
     * @param  array{behavior?: ?string, resumes_at?: ?int}|null  $pause
     * @return array{pause_collection_behavior: ?string, pause_collection_resumes_at: ?CarbonImmutable}
     */
    private function pauseAttributes(?array $pause, CarbonImmutable $now): array
    {
        if (! $pause || empty($pause['behavior'])) {
            return ['pause_collection_behavior' => null, 'pause_collection_resumes_at' => null];
        }

        if (! in_array($pause['behavior'], ['keep_as_draft', 'mark_uncollectible', 'void'], true)) {
            throw BillingException::invalid('pause_collection[behavior] must be keep_as_draft, mark_uncollectible or void.', 'pause_collection');
        }

        $resumesAt = isset($pause['resumes_at']) ? CarbonImmutable::createFromTimestampUTC((int) $pause['resumes_at']) : null;

        if ($resumesAt && $resumesAt->lessThanOrEqualTo($now)) {
            throw BillingException::invalid('pause_collection[resumes_at] must be in the future.', 'pause_collection');
        }

        return ['pause_collection_behavior' => $pause['behavior'], 'pause_collection_resumes_at' => $resumesAt];
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $current
     * @return array{end_behavior: array{missing_payment_method: string, billing_cycle_anchor: string}}
     */
    private function trialSettings(?array $settings, ?array $current = null): array
    {
        $end = array_merge(
            ['missing_payment_method' => 'create_invoice', 'billing_cycle_anchor' => 'now'],
            $current['end_behavior'] ?? [],
            $settings['end_behavior'] ?? [],
        );

        if (! in_array($end['missing_payment_method'], ['create_invoice', 'cancel', 'pause'], true)) {
            throw BillingException::invalid('trial_settings[end_behavior][missing_payment_method] must be create_invoice, cancel or pause.', 'trial_settings');
        }

        if (! in_array($end['billing_cycle_anchor'], ['now', 'unchanged'], true)) {
            throw BillingException::invalid('trial_settings[end_behavior][billing_cycle_anchor] must be now or unchanged.', 'trial_settings');
        }

        return ['end_behavior' => $end];
    }

    /** @param  array<string, mixed>  $options */
    private function createTrialEnd(array $options, CarbonImmutable $now): ?CarbonImmutable
    {
        $hasEnd = isset($options['trial_end']);
        $hasDays = isset($options['trial_period_days']);

        if ($hasEnd && $hasDays) {
            throw BillingException::invalid('trial_end and trial_period_days are mutually exclusive.', 'trial_end');
        }

        if ($hasDays) {
            $days = (int) $options['trial_period_days'];

            if ($days < 1 || $days > self::MAX_TRIAL_DAYS) {
                throw BillingException::invalid('trial_period_days must be between 1 and 730.', 'trial_period_days');
            }

            return $now->addDays($days);
        }

        if (! $hasEnd || $options['trial_end'] === 'now') {
            return null;
        }

        $end = CarbonImmutable::createFromTimestampUTC((int) $options['trial_end']);

        if ($end->lessThanOrEqualTo($now) || $end->greaterThan($now->addYears(2))) {
            throw BillingException::invalid('trial_end must be in the future and at most two years away.', 'trial_end');
        }

        return $end;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: ?CarbonImmutable, 1: bool}
     */
    private function createCancellation(array $options, CarbonImmutable $now, Period $period): array
    {
        $atPeriodEnd = (bool) ($options['cancel_at_period_end'] ?? false);

        if ($atPeriodEnd && ! empty($options['cancel_at'])) {
            throw BillingException::invalid('cancel_at and cancel_at_period_end cannot be combined.', 'cancel_at');
        }

        if ($atPeriodEnd) {
            return [$period->end, true];
        }

        if (empty($options['cancel_at'])) {
            return [null, false];
        }

        $at = in_array($options['cancel_at'], ['min_period_end', 'max_period_end', 'max_billed_until'], true)
            ? $period->end
            : CarbonImmutable::createFromTimestampUTC((int) $options['cancel_at']);

        if ($at->lessThanOrEqualTo($now)) {
            throw BillingException::invalid('cancel_at must be in the future.', 'cancel_at');
        }

        return [$at, false];
    }

    /** @param  array<string, mixed>  $params */
    private function wantsAnchorNow(array $params, bool $inTrial): bool
    {
        $anchor = $params['billing_cycle_anchor'] ?? 'unchanged';

        if (! in_array($anchor, ['now', 'unchanged'], true)) {
            throw BillingException::invalid('billing_cycle_anchor must be now or unchanged on update.', 'billing_cycle_anchor');
        }

        if ($anchor === 'now' && $inTrial) {
            throw BillingException::invalid('Use trial_end=now to end a trial; billing_cycle_anchor cannot be reset while trialing.', 'billing_cycle_anchor');
        }

        return $anchor === 'now';
    }

    /** @param  array<string, mixed>  $params */
    private function assertUpdatable(Subscription $subscription, array $params): void
    {
        if ($subscription->status->isTerminal()) {
            throw new BillingException('Subscription :id has ended and cannot be updated.', errorCode: 'subscription_ended', replace: ['id' => $subscription->id]);
        }

        if ($subscription->status === SubscriptionStatus::Incomplete) {
            $blocked = array_diff(array_keys($params), [...self::INCOMPLETE_EDITABLE, 'proration_behavior', 'payment_behavior']);

            if ($blocked !== []) {
                throw new BillingException('An incomplete subscription can only change metadata, description and default_payment_method until its first invoice is paid.', param: reset($blocked), errorCode: 'subscription_incomplete');
            }
        }
    }

    private function assertPaymentBehavior(string $given, array $allowed): void
    {
        if (! in_array($given, $allowed, true)) {
            throw new BillingException('payment_behavior=:given is not supported; payment results are reported asynchronously.', param: 'payment_behavior', errorCode: 'parameter_unsupported', replace: ['given' => $given]);
        }
    }

    private function assertCapacity(Customer $customer): void
    {
        $open = Subscription::query()
            ->where('customer_id', $customer->id)
            ->whereNotIn('status', [SubscriptionStatus::Canceled->value, SubscriptionStatus::IncompleteExpired->value])
            ->count();

        if ($open >= self::MAX_OPEN_PER_CUSTOMER) {
            throw BillingException::invalid('A customer can have at most 500 active subscriptions.', 'customer');
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{price: Price, quantity: int|null, tax_rates: list<string>, metadata: array<string, string>}>
     */
    private function resolveNewItems(array $items): array
    {
        if ($items === []) {
            throw new BillingException('A subscription needs at least one item.', param: 'items', errorCode: 'parameter_missing');
        }

        if (count($items) > self::MAX_ITEMS) {
            throw BillingException::invalid('A subscription can have at most 20 items.', 'items');
        }

        $lines = [];

        foreach ($items as $item) {
            $price = $this->findPrice((string) ($item['price'] ?? ''), 'items');

            if ($lines !== [] && ! $lines[0]['price']->sameIntervalAs($price)) {
                throw BillingException::invalid('All items of a subscription must share one billing interval.', 'items');
            }

            if (collect($lines)->contains(fn ($line) => $line['price']->id === $price->id)) {
                throw BillingException::invalid('Price :id appears twice.', 'items', replace: ['id' => $price->id]);
            }

            if ($price->isMetered() && isset($item['quantity'])) {
                throw BillingException::invalid('quantity cannot be set on metered prices.', 'items');
            }

            $lines[] = [
                'price' => $price,
                'quantity' => $price->isMetered() ? null : (int) ($item['quantity'] ?? 1),
                'tax_rates' => $this->taxRateIds($item['tax_rates'] ?? []),
                'metadata' => array_map('strval', array_filter($item['metadata'] ?? [], fn ($v) => $v !== null && $v !== '')),
                'discounts' => (array) ($item['discounts'] ?? []),
            ];
        }

        return $lines;
    }

    private function findPrice(string $id, string $param): Price
    {
        $price = Price::query()->with('product')->find($id) ?? throw BillingException::noSuch("No such price: ':id'", $param, replace: ['id' => $id]);
        $price->assertUsable();

        if ($param === 'items' && ! $price->isRecurring()) {
            throw BillingException::invalid('Price :id is not recurring; use add_invoice_items for one-time charges.', $param, replace: ['id' => $id]);
        }

        return $price;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function taxRateIds(array $ids): array
    {
        $resolved = [];

        foreach ($ids as $id) {
            $rate = TaxRate::query()->find($id) ?? throw BillingException::noSuch("No such tax rate: ':id'", 'tax_rates', replace: ['id' => $id]);
            $rate->assertUsable();
            $resolved[] = $rate->id;
        }

        return array_values(array_unique($resolved));
    }

    private function assertCurrency(Customer $customer, string $currency): void
    {
        if ($customer->currency && $customer->currency !== $currency) {
            throw BillingException::invalid('Customer is billed in :currency, not :requested.', 'items', replace: ['currency' => $customer->currency, 'requested' => $currency]);
        }
    }

    private function assertNotEnded(Subscription $subscription): void
    {
        if ($subscription->status->isTerminal()) {
            throw new BillingException('Subscription :id has ended.', errorCode: 'subscription_ended', replace: ['id' => $subscription->id]);
        }
    }

    private function periodContaining(CarbonImmutable $anchor, CarbonImmutable $at, RecurringInterval $interval, int $count): Period
    {
        $n = 1;

        while ($interval->add($anchor, $count * $n)->lessThanOrEqualTo($at)) {
            $n++;
        }

        return new Period($interval->add($anchor, $count * ($n - 1)), $interval->add($anchor, $count * $n));
    }

    private function licensedTotal(Subscription $subscription): int
    {
        return $subscription->items->sum(fn (SubscriptionItem $i) => $i->price->isMetered() ? 0 : $i->price->amountForQuantity((int) $i->quantity, $subscription->currency));
    }

    /** @param  array<string, array{price: Price, quantity: int}>  $lines */
    private function isFree(array $lines, string $currency): bool
    {
        return collect($lines)->every(fn (array $l) => $l['price']->amountForQuantity($l['price']->isMetered() ? 1 : $l['quantity'], $currency) === 0);
    }

    /** @return array<string, array{price: Price, quantity: int}> */
    private function lines(Subscription $subscription): array
    {
        return $this->prorations->linesOf($subscription);
    }

    /** @return array<string, mixed> */
    private function snapshot(Subscription $subscription): array
    {
        $subscription->refresh()->load(['items.price.product', 'discounts.coupon']);

        return (new SubscriptionResource($subscription))->resolve();
    }

    private function hasBillableFinalItems(Subscription $subscription, Period $period, CarbonImmutable $now): bool
    {
        if ($this->invoices->hasPendingItems($subscription)) {
            return true;
        }

        return $subscription->status !== SubscriptionStatus::Trialing && $subscription->items->contains(
            fn (SubscriptionItem $i) => $i->price->isMetered() && $i->usageBetween($period->start, $now) > 0
        );
    }

    /**
     * Payment is merchant-reported: an open charge_automatically invoice asks the merchant to collect via
     * invoice.payment_requested. The cadence after the first request belongs to the billing engine.
     */
    private function requestPayment(?Invoice $invoice): void
    {
        if (! $invoice) {
            return;
        }

        $invoice->refresh();

        if (! $invoice->isOpen() || $invoice->collection_method !== CollectionMethod::ChargeAutomatically) {
            return;
        }

        $this->invoices->requestPayment($invoice);
    }
}
