<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\CouponDuration;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Patch;
use App\Billing\Support\Period;
use App\Billing\Support\PriceCalculator;
use App\Billing\Support\QuoteTerms;
use App\Billing\Support\Sequences;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLineItem;
use App\Models\InvoicePayment;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\TaxRate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceService
{
    public const MAX_LINES = 250;

    private const DRAFT_FIELDS = [
        'collection_method', 'auto_advance', 'days_until_due', 'due_date', 'description', 'footer', 'statement_descriptor',
        'custom_fields', 'default_tax_rates', 'discounts', 'effective_at', 'automatically_finalizes_at', 'number', 'metadata',
        'automatic_tax',
    ];

    private const OPEN_FIELDS = ['metadata', 'description', 'footer', 'custom_fields', 'due_date', 'auto_advance'];

    public function __construct(
        private readonly EventRecorder $events,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly InvoiceCalculator $calculator,
        private readonly DiscountService $discounts,
    ) {}

    /**
     * Build a draft invoice for a subscription.
     *
     * Licensed items are billed in advance for $advance; metered items in arrears for $arrears.
     * Pending invoice items (prorations, one-off charges) are always swept in.
     */
    public function draftForSubscription(
        Subscription $subscription,
        BillingReason $reason,
        ?Period $advance = null,
        ?Period $arrears = null,
        bool $trial = false,
        ?Period $fullPeriod = null,
        bool $deferUsage = false,
    ): Invoice {
        $subscription->loadMissing('items.price.product', 'customer');
        $period = $advance ?? $arrears;

        return DB::transaction(function () use ($subscription, $reason, $advance, $arrears, $trial, $period, $fullPeriod, $deferUsage): Invoice {
            $invoice = Invoice::create([
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'status' => InvoiceStatus::Draft,
                'billing_reason' => $reason,
                'collection_method' => $subscription->collection_method,
                'currency' => $subscription->currency,
                'period_start' => $period?->start,
                'period_end' => $period?->end,
                'auto_advance' => true,
                'days_until_due' => $subscription->days_until_due,
                'default_tax_rates' => (QuoteTerms::taxRates() ?? $this->defaultTaxRates($subscription, $subscription->customer)) ?: null,
                'automatic_tax_enabled' => (bool) $subscription->automatic_tax_enabled,
            ]);

            $lines = $this->subscriptionLines($subscription, $advance, $arrears, $trial, $fullPeriod, $deferUsage);

            if ($deferUsage && $this->hasUsageLines($lines)) {
                // Late meter events still count until the invoice is finalized (see refreshUsage()); the discounts
                // active now are pinned so one expiring in the meantime still applies.
                $invoice->update(['automatically_finalizes_at' => now()->addHour(), 'discount_ids' => $this->discountsFor($invoice)->pluck('id')->all()]);
            }

            // Only as many pending items as fit, oldest first: more than MAX_LINES would refuse the invoice and stop
            // the renewal for good. The rest stay pending for the next invoice.
            $claimed = $this->addLines($invoice, [
                ...$lines,
                ...$this->pendingLines($invoice->customer_id, $invoice->subscription_id, $invoice->currency, self::MAX_LINES - count($lines)),
            ]);
            $this->recalculate($invoice);
            $this->events->record('invoice.created', $invoice);
            $this->recordClaimed($claimed);

            return $invoice;
        });
    }

    /**
     * One-off invoice for a customer. Nothing is swept in unless asked for.
     *
     * @param  array<string, mixed>  $data  see InvoicesController for the accepted keys
     */
    public function createDraft(Customer $customer, array $data): Invoice
    {
        $method = CollectionMethod::from($data['collection_method'] ?? CollectionMethod::ChargeAutomatically->value);

        if ($method !== CollectionMethod::SendInvoice && (isset($data['days_until_due']) || isset($data['due_date']))) {
            throw BillingException::invalid('days_until_due and due_date can only be set when collection_method is send_invoice.', isset($data['days_until_due']) ? 'days_until_due' : 'due_date');
        }

        $subscription = isset($data['subscription'])
            ? Subscription::query()->find($data['subscription']) ?? throw BillingException::noSuch("No such subscription: ':id'", 'subscription', replace: ['id' => $data['subscription']])
            : null;

        if ($subscription && $subscription->customer_id !== $customer->id) {
            throw BillingException::invalid('The subscription does not belong to this customer.', 'subscription');
        }

        $include = ($data['pending_invoice_items_behavior'] ?? 'exclude') === 'include';
        $currency = isset($data['currency']) ? strtolower($data['currency']) : null;
        $currency ??= $subscription?->currency ?? $customer->currency
            ?? ($include ? $this->sweepable($customer->id, $subscription?->id, null)->value('currency') : null)
            ?? config('billing.default_currency', 'usd');

        $this->assertCurrency($customer, $currency);

        if (isset($data['number'])) {
            $this->assertNumberFree($data['number']);
        }

        $autoAdvance = (bool) ($data['auto_advance'] ?? false);

        return DB::transaction(function () use ($customer, $data, $method, $subscription, $include, $currency, $autoAdvance): Invoice {
            $invoice = Invoice::create([
                'customer_id' => $customer->id,
                'subscription_id' => $subscription?->id,
                'status' => InvoiceStatus::Draft,
                'billing_reason' => BillingReason::Manual,
                'collection_method' => $method,
                'currency' => $currency,
                'number' => $data['number'] ?? null,
                'description' => $data['description'] ?? null,
                'footer' => $data['footer'] ?? $customer->invoiceSettings()['footer'],
                'statement_descriptor' => $data['statement_descriptor'] ?? null,
                'custom_fields' => $data['custom_fields'] ?? $customer->invoiceSettings()['custom_fields'],
                'auto_advance' => $autoAdvance,
                'automatically_finalizes_at' => $data['automatically_finalizes_at'] ?? ($autoAdvance ? now()->addHour() : null),
                'effective_at' => $data['effective_at'] ?? null,
                'days_until_due' => $method === CollectionMethod::SendInvoice ? ($data['days_until_due'] ?? null) : null,
                'due_date' => $method === CollectionMethod::SendInvoice ? ($data['due_date'] ?? null) : null,
                'default_tax_rates' => (isset($data['default_tax_rates'])
                    ? $this->resolveTaxRates($data['default_tax_rates'])
                    : $this->defaultTaxRates($subscription, $customer)) ?: null,
                'automatic_tax_enabled' => (bool) ($data['automatic_tax']['enabled'] ?? $subscription?->automatic_tax_enabled ?? false),
                'metadata' => $data['metadata'] ?? null,
            ]);

            $claimed = $include ? $this->addLines($invoice, $this->pendingLines($customer->id, $subscription?->id, $currency, self::MAX_LINES)) : [];

            if (array_key_exists('discounts', $data)) {
                $this->setDiscounts($invoice, $data['discounts']);
            }

            $this->recalculate($invoice);
            $this->events->record('invoice.created', $invoice);
            $this->recordClaimed($claimed);

            return $invoice;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Invoice $invoice, array $data): Invoice
    {
        return DB::transaction(function () use ($invoice, $data): Invoice {
            $invoice = $this->lock($invoice);

            $allowed = match ($invoice->status) {
                InvoiceStatus::Draft => self::DRAFT_FIELDS,
                InvoiceStatus::Open, InvoiceStatus::Uncollectible => self::OPEN_FIELDS,
                default => ['metadata'],
            };

            foreach (array_keys($data) as $key) {
                if (! in_array($key, $allowed, true)) {
                    throw new BillingException("This invoice is :status and ':key' can no longer be changed.", param: $key, errorCode: 'invoice_not_editable', replace: ['status' => $invoice->status->value, 'key' => $key]);
                }
            }

            $before = $invoice->toResource()->resolve();
            $changes = array_intersect_key($data, array_flip(['description', 'footer', 'statement_descriptor', 'custom_fields', 'effective_at', 'due_date']));

            if (array_key_exists('metadata', $data)) {
                $changes['metadata'] = Patch::metadata($invoice->metadata, $data['metadata']);
            }

            if (isset($data['collection_method'])) {
                $changes['collection_method'] = CollectionMethod::from($data['collection_method']);

                if ($changes['collection_method'] === CollectionMethod::ChargeAutomatically) {
                    $changes += ['due_date' => null, 'days_until_due' => null];
                }
            }

            $method = $changes['collection_method'] ?? $invoice->collection_method;

            if ($method !== CollectionMethod::SendInvoice && (($data['due_date'] ?? null) || isset($data['days_until_due']))) {
                throw BillingException::invalid('days_until_due and due_date can only be set when collection_method is send_invoice.', 'due_date');
            }

            if (isset($data['days_until_due'])) {
                $changes['days_until_due'] = $data['days_until_due'];
                $changes['due_date'] = null;
            }

            if (isset($data['number']) && $data['number'] !== $invoice->number) {
                $this->assertNumberFree($data['number']);
                $changes['number'] = $data['number'];
            }

            if (isset($data['default_tax_rates'])) {
                $changes['default_tax_rates'] = $this->resolveTaxRates($data['default_tax_rates']) ?: null;
            }

            if (isset($data['automatic_tax']['enabled'])) {
                $changes['automatic_tax_enabled'] = (bool) $data['automatic_tax']['enabled'];
            }

            if (array_key_exists('auto_advance', $data)) {
                $changes['auto_advance'] = (bool) $data['auto_advance'];
                $changes['automatically_finalizes_at'] = $changes['auto_advance'] ? ($invoice->automatically_finalizes_at ?? now()->addHour()) : null;
            }

            if (isset($data['automatically_finalizes_at'])) {
                $changes['automatically_finalizes_at'] = $data['automatically_finalizes_at'];
            }

            $invoice->update($changes);

            if (array_key_exists('discounts', $data)) {
                $this->setDiscounts($invoice, $data['discounts']);
            }

            if ($invoice->status === InvoiceStatus::Draft) {
                $this->recalculate($invoice);
            }

            $previous = Patch::previous($before, $invoice->refresh()->toResource()->resolve());

            if ($previous !== []) {
                $this->events->record('invoice.updated', $invoice, $previous);
            }

            return $invoice;
        });
    }

    /** One-off drafts only; the items on it go back to pending. */
    public function delete(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $invoice = $this->lock($invoice);

            if ($invoice->status !== InvoiceStatus::Draft || $invoice->billing_reason !== BillingReason::Manual) {
                throw new BillingException('Only draft invoices created through the API can be deleted; void finalized invoices instead.', errorCode: 'invoice_not_deletable');
            }

            $this->events->record('invoice.deleted', $invoice);

            InvoiceItem::query()->where('invoice_id', $invoice->id)->get()->each(fn (InvoiceItem $item) => $item->update(['invoice_id' => null]));
            Discount::query()->where('invoice_id', $invoice->id)->get()->each(fn (Discount $d) => $this->discounts->end($d));
            $invoice->lines()->delete();
            $invoice->delete();

            return $invoice;
        });
    }

    public function hasPendingItems(Subscription $subscription): bool
    {
        return InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->exists();
    }

    /**
     * Recompute every amount of a draft from its lines.
     */
    public function recalculate(Invoice $invoice): void
    {
        $lines = $invoice->lines()->orderBy('id')->get();
        $invoice->loadMissing('customer');

        $calculatorLines = $lines->map(fn (InvoiceLineItem $line) => $this->calculatorLine($line))->all();
        $defaultRates = $this->ids($invoice->default_tax_rates);
        $taxStatus = null;

        if ($invoice->automatic_tax_enabled) {
            ['lines' => $calculatorLines, 'status' => $taxStatus] = app(AutomaticTaxService::class)->apply($calculatorLines, $invoice->customer, $invoice->currency);
            $defaultRates = [];
        }

        $result = $this->calculator->compute(
            $calculatorLines,
            $this->discountsFor($invoice),
            $invoice->currency,
            $defaultRates,
            $this->isTaxExempt($invoice->customer),
        );

        foreach ($lines->values() as $i => $line) {
            $line->update([
                'exempt_amount' => $result['lines'][$i]['exempt_amount'],
                'discount_amount' => $result['lines'][$i]['discount_amount'],
                'discount_amounts' => $result['lines'][$i]['discount_amounts'] ?: null,
                'tax_amount' => $result['lines'][$i]['tax_amount'],
                'taxes' => $result['lines'][$i]['taxes'] ?: null,
            ]);
        }

        $attributes = [
            'subtotal' => $result['subtotal'],
            'subtotal_excluding_tax' => $result['subtotal_excluding_tax'],
            'total_discount_amount' => $result['discount_total'],
            'total_discount_amounts' => $result['discount_amounts'] ?: null,
            'total_taxes' => $result['taxes'] ?: null,
            'tax' => $result['tax'],
            'total' => $result['total'],
            'total_excluding_tax' => $result['total_excluding_tax'],
            'automatic_tax_status' => $taxStatus,
        ];

        if ($invoice->status === InvoiceStatus::Draft) {
            $attributes += ['amount_due' => max(0, $result['total']), 'amount_remaining' => max(0, $result['total'])];
        }

        $invoice->update($attributes);
        $invoice->setRelation('lines', $lines);
    }

    /**
     * Lock the invoice: number it, apply the customer balance and open it for payment.
     * A zero amount due is marked paid straight away.
     */
    public function finalize(Invoice $invoice, ?bool $autoAdvance = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $autoAdvance): Invoice {
            $invoice = $this->lock($invoice);

            if ($invoice->status !== InvoiceStatus::Draft) {
                throw new BillingException('Invoice :id is :status; only drafts can be finalized.', errorCode: 'invoice_not_draft', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
            }

            $customer = Customer::withTrashed()->lockForUpdate()->findOrFail($invoice->customer_id);

            if ($invoice->automatic_tax_enabled) {
                app(AutomaticTaxService::class)->assertLocation($customer);
            }

            $this->refreshUsage($invoice);
            $this->recalculate($invoice);

            // Credit grants come first (pre-tax, so the tax is computed again), then the customer balance.
            $credits = app(CreditGrantService::class)->applyToInvoice($invoice);
            $credits['entries'] === [] || $this->recalculate($invoice);

            $total = $invoice->total;
            $starting = in_array($customer->currency, [null, $invoice->currency], true) ? $customer->balance : 0;

            ['amount_due' => $amountDue, 'ending' => $ending] = $this->balanceEffect($total, $starting);

            if ($ending !== $starting) {
                app(CustomerBalanceService::class)->apply($customer, $ending - $starting, 'applied_to_invoice', $invoice->currency, ['invoice_id' => $invoice->id]);
            }

            $sendInvoice = $invoice->collection_method === CollectionMethod::SendInvoice;

            $invoice->update([
                'number' => $invoice->number ?? $this->nextNumber(),
                'status' => InvoiceStatus::Open,
                'auto_advance' => $autoAdvance ?? $invoice->auto_advance,
                'automatically_finalizes_at' => null,
                'last_finalization_error' => null,
                'held_at' => null,
                'customer_email' => $customer->email,
                'customer_name' => $customer->name ?? $customer->business_name,
                'customer_phone' => $customer->phone,
                'customer_address' => $customer->address,
                'customer_tax_exempt' => $customer->tax_exempt,
                'starting_balance' => $starting,
                'ending_balance' => $ending,
                'total_pretax_credit_amounts' => $credits['entries'] ?: null,
                'amount_due' => $amountDue,
                'amount_remaining' => $amountDue,
                'due_date' => $sendInvoice
                    ? ($invoice->due_date ?? now()->addDays($invoice->days_until_due ?? $invoice->subscription?->days_until_due ?? config('billing.default_days_until_due')))
                    : null,
                'effective_at' => $invoice->effective_at ?? now(),
                'finalized_at' => now(),
                'calculation_version' => InvoiceCalculator::VERSION,
                'hosted_token' => rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '='),
            ]);

            $this->consumeOnceDiscounts($invoice);
            $this->events->record('invoice.finalized', $invoice);

            if ($amountDue === 0) {
                $this->settle($invoice);
            }

            return $invoice->refresh();
        });
    }

    /**
     * Finalize a new subscription invoice as its pause_collection says (docs/specs/subscriptions-schedules.md 5.6):
     * keep_as_draft leaves it a draft, mark_uncollectible and void close it, so it is never collected.
     */
    public function finalizeForSubscription(Subscription $subscription, Invoice $invoice): Invoice
    {
        $behavior = $subscription->pause_collection_behavior;

        if ($behavior === 'keep_as_draft') {
            $invoice->update(['auto_advance' => false, 'automatically_finalizes_at' => null]);

            return $invoice;
        }

        $invoice = $this->finalizeOrDefer($invoice);

        return match (true) {
            $invoice->isOpen() && $behavior === 'mark_uncollectible' => $this->markUncollectible($invoice, manual: false),
            $invoice->isOpen() && $behavior === 'void' => $this->void($invoice),
            default => $invoice,
        };
    }

    /** An unpaid subscription's renewal stays a draft until SubscriptionLifecycle::releaseHeldInvoices(). */
    public function hold(Invoice $invoice): Invoice
    {
        $invoice->update(['auto_advance' => false, 'automatically_finalizes_at' => null, 'held_at' => now()]);

        return $invoice;
    }

    /** Merchant-visible standing (docs/specs/customers-catalog.md 1.5): set by overdue/failed invoices, cleared by API payments. */
    public function setDelinquent(Invoice $invoice, bool $delinquent): void
    {
        Customer::withTrashed()->whereKey($invoice->customer_id)->where('delinquent', ! $delinquent)->update(['delinquent' => $delinquent]);
    }

    /** @return Collection<int, string> drafts whose automatic finalization time has come */
    public function dueDraftIds(): Collection
    {
        return Invoice::query()
            ->where('status', InvoiceStatus::Draft)
            ->where('auto_advance', true)
            ->where('automatically_finalizes_at', '<=', now())
            ->pluck('id');
    }

    /** Finalizes one due draft, atomically with its pause_collection outcome. Run inside a billing context. */
    public function finalizeDueDraft(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $subscriptionId = Invoice::query()->whereKey($id)->value('subscription_id');
            // Same lock order as the engine's renewal: subscription, then invoice.
            $subscription = $subscriptionId ? Subscription::query()->lockForUpdate()->find($subscriptionId) : null;
            $invoice = Invoice::query()->lockForUpdate()->find($id);

            if ($invoice?->status !== InvoiceStatus::Draft || ! $invoice->auto_advance
                || $invoice->automatically_finalizes_at === null || $invoice->automatically_finalizes_at->isFuture()) {
                return;
            }

            // Like the engine's settle(): an unpaid subscription's renewal is held until recover() releases it.
            if ($subscription?->status === SubscriptionStatus::Unpaid && $invoice->billing_reason === BillingReason::SubscriptionCycle) {
                $this->hold($invoice);

                return;
            }

            // A pause_collection set during the deferred window still applies to the subscription's draft.
            $subscription ? $this->finalizeForSubscription($subscription, $invoice) : $this->finalizeOrDefer($invoice);
        });
    }

    /**
     * Automatic finalization of a draft whose customer has no tax location yet: the invoice stays a draft and is
     * tried again every hour for 72 hours (invoice.finalization_failed once, last_finalization_error on the invoice).
     */
    private function finalizeOrDefer(Invoice $invoice): Invoice
    {
        try {
            return $this->finalize($invoice);
        } catch (BillingException $e) {
            if ($e->errorCode !== 'customer_tax_location_invalid') {
                throw $e;
            }

            $invoice = $this->lock($invoice);
            $first = $invoice->last_finalization_error === null;
            $expired = $invoice->created_at->lessThan(now()->subHours(72));

            $invoice->update([
                'auto_advance' => ! $expired,
                'automatically_finalizes_at' => $expired ? null : now()->addHour(),
                'last_finalization_error' => ['type' => 'invalid_request_error', 'code' => $e->errorCode, 'message' => $e->getMessage()],
            ]);
            $first && $this->events->record('invoice.finalization_failed', $invoice);

            return $invoice;
        }
    }

    /**
     * The one code path for money arriving: the merchant's pay report, a provider callback or a payment object.
     *
     * @param  array{amount?: ?int, reference?: ?string, out_of_band?: bool, paid_at?: ?\DateTimeInterface, payment?: ?Payment}  $report
     */
    public function recordPayment(Invoice $invoice, array $report = []): Invoice
    {
        return DB::transaction(function () use ($invoice, $report): Invoice {
            // Same lock order as DunningService (subscription, then invoice): settling recovers the subscription.
            $subscription = $invoice->subscription_id ? Subscription::query()->lockForUpdate()->find($invoice->subscription_id) : null;
            $invoice = $this->lock($invoice);
            $invoice->setRelation('subscription', $subscription);
            $payment = $report['payment'] ?? null;
            $outOfBand = (bool) ($report['out_of_band'] ?? false);
            $reference = $report['reference'] ?? ($payment ? ($payment->provider_reference ?? $payment->id) : null);

            if ($reference !== null && $invoice->invoicePayments()->where('reference', $reference)->exists()) {
                return $invoice;
            }

            match ($invoice->status) {
                InvoiceStatus::Paid => throw new BillingException('Invoice :id is already paid.', errorCode: 'invoice_already_paid', replace: ['id' => $invoice->id]),
                InvoiceStatus::Void => throw new BillingException('Invoice :id is void and cannot be paid.', errorCode: 'invoice_not_payable', replace: ['id' => $invoice->id]),
                InvoiceStatus::Draft => throw new BillingException('Finalize the invoice before reporting a payment.', errorCode: 'invoice_not_open'),
                default => null,
            };

            if ($reference === null && ! $outOfBand) {
                throw BillingException::invalid('payment_reference is required unless paid_out_of_band is true.', 'payment_reference');
            }

            $amount = $report['amount'] ?? $invoice->amount_remaining;

            if ($amount < 1) {
                throw BillingException::invalid('The payment amount must be at least 1.', 'amount');
            }

            $paidAt = isset($report['paid_at']) ? CarbonImmutable::instance($report['paid_at']) : CarbonImmutable::now();

            if ($paidAt->isAfter(now()->addMinutes(5)) || $paidAt->isBefore($invoice->finalized_at->subDay())) {
                throw BillingException::invalid('paid_at must be between the invoice finalization and now.', 'paid_at');
            }

            $applied = min($amount, $invoice->amount_remaining);
            $excess = $amount - $applied;

            $ledger = InvoicePayment::create([
                'invoice_id' => $invoice->id,
                'payment_id' => $payment?->id,
                'amount' => $applied,
                'currency' => $invoice->currency,
                'reference' => $reference,
                'out_of_band' => $outOfBand,
                'paid_at' => $paidAt,
            ]);
            $this->events->record('invoice_payment.paid', $ledger);

            $remaining = $invoice->amount_remaining - $applied;
            $before = ['amount_paid' => $invoice->amount_paid, 'amount_remaining' => $invoice->amount_remaining];

            $invoice->update([
                'amount_paid' => $invoice->amount_paid + $applied,
                'amount_paid_out_of_band' => $invoice->amount_paid_out_of_band + ($outOfBand ? $applied : 0),
                'amount_remaining' => $remaining,
                'attempted' => true,
                'last_payment_reference' => $reference ?? $invoice->last_payment_reference,
                'last_payment_error' => null,
            ]);

            if ($remaining > 0) {
                $outOfBand || $this->events->record('invoice.payment_succeeded', $invoice);
                $this->events->record('invoice.updated', $invoice, $before);

                return $invoice;
            }

            if ($excess > 0) {
                app(CustomerBalanceService::class)->apply($invoice->customer, -$excess, 'invoice_overpaid', $invoice->currency, ['invoice_id' => $invoice->id]);
            }

            $this->setDelinquent($invoice, false);
            $this->settle($invoice, $paidAt, $outOfBand, $excess, announcePayment: ! $outOfBand);

            return $invoice;
        });
    }

    /** A credit note brought the amount remaining to zero: the invoice counts as paid, without a payment. */
    public function settleCredited(Invoice $invoice): void
    {
        $this->settle($invoice);
    }

    /** Payment-object entry point used by PaymentService. */
    public function markPaid(Invoice $invoice, ?Payment $payment = null, bool $outOfBand = false): Invoice
    {
        return $this->recordPayment($invoice, [
            'payment' => $payment,
            'amount' => $payment?->amount,
            'out_of_band' => $outOfBand,
        ]);
    }

    /**
     * Starts merchant collection (first invoice.payment_requested) for an open charge_automatically invoice.
     * Later requests and escalation are owned by DunningService via the billing engine.
     */
    public function requestPayment(Invoice $invoice): bool
    {
        if ($invoice->status !== InvoiceStatus::Open || $invoice->collection_method !== CollectionMethod::ChargeAutomatically) {
            return false;
        }

        return app(DunningService::class)->process($invoice->id);
    }

    public function paymentFailed(Invoice $invoice, ?string $code = null, ?string $message = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $code, $message): Invoice {
            // Same lock order as DunningService (subscription, then invoice) to avoid deadlocks.
            if ($invoice->subscription_id) {
                Subscription::query()->lockForUpdate()->find($invoice->subscription_id);
            }

            $invoice = $this->lock($invoice);

            if ($invoice->status !== InvoiceStatus::Open) {
                throw new BillingException('Invoice :id is :status; only open invoices can have a failed payment.', errorCode: 'invoice_not_open', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
            }

            $invoice->update([
                'attempted' => true,
                'last_payment_error' => array_filter(['code' => $code ?? 'payment_failed', 'message' => $message], fn ($v) => $v !== null),
            ]);

            app(DunningService::class)->paymentFailed($invoice);

            return $invoice->refresh();
        });
    }

    public function send(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $invoice = $this->lock($invoice);

            if ($invoice->status !== InvoiceStatus::Open) {
                throw new BillingException('Invoice :id is :status; only open invoices can be sent.', errorCode: 'invoice_not_open', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
            }

            $invoice->update(['sent_at' => now(), 'hosted_link_renewed_at' => now()]);
            $this->events->record('invoice.sent', $invoice);

            return $invoice;
        });
    }

    public function void(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $invoice = $this->lock($invoice);

            if ($invoice->status === InvoiceStatus::Void) {
                return $invoice;
            }

            if (! in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::Uncollectible], true)) {
                throw new BillingException('Invoice :id is :status; only open or uncollectible invoices can be voided.', errorCode: 'invoice_not_voidable', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
            }

            if ($invoice->amount_paid > 0) {
                throw new BillingException('Invoice :id is partially paid and cannot be voided; credit or refund the payment instead.', errorCode: 'invoice_not_voidable', replace: ['id' => $invoice->id]);
            }

            app(CreditGrantService::class)->reverseForInvoice($invoice);

            // Undo whatever this invoice did to the customer's balance.
            $customer = Customer::withTrashed()->lockForUpdate()->findOrFail($invoice->customer_id);
            $applied = ($invoice->ending_balance ?? 0) - ($invoice->starting_balance ?? 0);

            if ($applied !== 0) {
                app(CustomerBalanceService::class)->apply($customer, -$applied, 'unapplied_from_invoice', $invoice->currency, ['invoice_id' => $invoice->id]);
            }

            $this->cancelOpenPayments($invoice);

            $invoice->update([
                'status' => InvoiceStatus::Void,
                'amount_remaining' => 0,
                'auto_advance' => false,
                'next_payment_attempt' => null,
                'voided_at' => now(),
            ]);

            $this->events->record('invoice.voided', $invoice);
            app(PendingUpdateService::class)->invoiceVoided($invoice);

            // Only a payment activates an incomplete subscription; with its first invoice voided it just expires.
            if ($invoice->subscription && $invoice->subscription->status !== SubscriptionStatus::Incomplete) {
                $this->lifecycle->recover($invoice->subscription);
            }

            return $invoice;
        });
    }

    /**
     * @param  bool  $manual  a merchant action (API, dashboard); dunning and pause_collection pass false, so the
     *                        subscription keeps its final-action status and the customer stays delinquent
     */
    public function markUncollectible(Invoice $invoice, bool $manual = true): Invoice
    {
        return DB::transaction(function () use ($invoice, $manual): Invoice {
            // Same lock order as recordPayment(): a manual write-off may recover the subscription.
            $subscription = $manual && $invoice->subscription_id ? Subscription::query()->lockForUpdate()->find($invoice->subscription_id) : null;
            $invoice = $this->lock($invoice);

            if ($invoice->status === InvoiceStatus::Uncollectible) {
                return $invoice;
            }

            if ($invoice->status !== InvoiceStatus::Open) {
                throw new BillingException('Invoice :id is :status; only open invoices can be marked uncollectible.', errorCode: 'invoice_not_open', replace: ['id' => $invoice->id, 'status' => $invoice->status->value]);
            }

            $invoice->update([
                'status' => InvoiceStatus::Uncollectible,
                'auto_advance' => false,
                'next_payment_attempt' => null,
                'marked_uncollectible_at' => now(),
            ]);

            $this->events->record('invoice.marked_uncollectible', $invoice);

            if ($manual) {
                $this->setDelinquent($invoice, false);

                // Like void(): forgiving the overdue invoice returns the subscription to good standing.
                if ($subscription && $subscription->status !== SubscriptionStatus::Incomplete) {
                    $this->lifecycle->recover($subscription);
                }
            }

            return $invoice;
        });
    }

    /**
     * Lines of the invoice a subscription is about to bill: licensed items in advance, metered usage in arrears.
     *
     * @return list<array<string, mixed>>
     */
    public function subscriptionLines(Subscription $subscription, ?Period $advance, ?Period $arrears, bool $trial = false, ?Period $fullPeriod = null, bool $keepEmptyUsage = false, ?CarbonInterface $discountsAt = null): array
    {
        $subscription->loadMissing('items.price.product');
        $lines = [];

        foreach ($subscription->items as $item) {
            $price = $item->price;
            $name = QuoteTerms::name($price->id) ?? $price->product->name;
            $base = [
                'subscription_item_id' => $item->id,
                'price_id' => $price->id,
                'product_id' => $price->product_id,
                'discountable' => true,
                'discount_ids' => $this->itemDiscountIds($item, $discountsAt ?? now()),
                'tax_rate_ids' => $item->tax_rates ?: null,
            ];

            if ($advance && ! $price->isMetered()) {
                $quantity = (int) $item->quantity;
                $amount = $trial ? 0 : $price->amountForQuantity($quantity, $subscription->currency);

                if ($fullPeriod && ! $trial) {
                    $amount = $this->prorate($amount, $fullPeriod, $advance);
                }

                $lines[] = $base + [
                    'description' => $trial ? "Trial period for {$name}" : "{$quantity} × {$name}",
                    'quantity' => $quantity,
                    'unit_amount' => $quantity > 0 ? (int) round($amount / $quantity) : $amount,
                    'amount' => $amount,
                    'period_start' => $advance->start,
                    'period_end' => $advance->end,
                ];
            }

            if ($arrears && $price->isMetered()) {
                $explained = app(UsageAggregator::class)->explain($item, $arrears->start, $arrears->end);
                $usage = $explained['quantity'];
                $amount = $price->amountForQuantity($usage, $subscription->currency);

                if ($usage > 0 || $amount > 0 || $keepEmptyUsage) {
                    $lines[] = $base + [
                        'description' => "{$usage} × {$name} (usage)",
                        'quantity' => $usage,
                        'unit_amount' => $usage > 0 ? (int) round($amount / $usage) : $amount,
                        'amount' => $amount,
                        'period_start' => $arrears->start,
                        'period_end' => $arrears->end,
                        'usage' => $explained,
                    ];
                }
            }
        }

        return $lines;
    }

    /**
     * The full billing interval that a shorter first period (trial ending before a later anchor) is a stub of;
     * null when the period is a whole interval.
     */
    public function stubOf(Subscription $subscription, Period $billed): ?Period
    {
        [$interval, $count] = $subscription->interval();
        $back = $interval->add($billed->end, -$count);
        // A month-end anchor's boundary before Feb 28 is Jan 31, not Jan 28.
        $boundary = $subscription->nextPeriodEnd($back->subSecond());
        $full = new Period($boundary->lessThan($billed->end) ? $boundary : $back, $billed->end);

        return $billed->start->greaterThan($full->start) ? $full : null;
    }

    private function prorate(int $amount, Period $full, Period $billed): int
    {
        $share = min($billed->seconds(), $full->seconds());

        return PriceCalculator::round(bcdiv(bcmul((string) $amount, (string) $share, 12), (string) $full->seconds(), 12));
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function hasUsageLines(array $lines): bool
    {
        return collect($lines)->contains(fn (array $line) => str_ends_with($line['description'], '(usage)'));
    }

    /**
     * Usage reported after a renewal invoice was drafted still belongs to its closed usage window: re-read it,
     * and drop usage lines that stay empty.
     */
    private function refreshUsage(Invoice $invoice): void
    {
        if ($invoice->billing_reason !== BillingReason::SubscriptionCycle) {
            return;
        }

        $invoice->lines()->whereNotNull('subscription_item_id')->whereNotNull('period_start')->whereNotNull('period_end')->get()
            ->each(function (InvoiceLineItem $line) use ($invoice): void {
                $item = SubscriptionItem::query()->with('price.product', 'subscription')->find($line->subscription_item_id);

                if (! $item || ! $item->price->isMetered()) {
                    return;
                }

                // The closed period bills at the price the line was drafted with, not one the item changed to since.
                if ($line->price_id && $line->price_id !== $item->price_id && ($drafted = Price::query()->with('product')->find($line->price_id))?->isMetered()) {
                    $item->setRelation('price', $drafted);
                }

                $explained = app(UsageAggregator::class)->explain($item, $line->period_start, $line->period_end);
                $usage = $explained['quantity'];
                $amount = $item->price->amountForQuantity($usage, $invoice->currency);

                if ($usage === 0 && $amount === 0) {
                    $line->delete();

                    return;
                }

                $line->update([
                    'description' => "{$usage} × {$item->price->product->name} (usage)",
                    'quantity' => $usage,
                    'unit_amount' => $usage > 0 ? (int) round($amount / $usage) : $amount,
                    'amount' => $amount,
                    'usage' => $explained,
                ]);
            });
    }

    /**
     * Pending invoice items as invoice line definitions (they carry `invoice_item_id` so adding the line claims the item).
     *
     * @return list<array<string, mixed>>
     */
    public function pendingLines(string $customerId, ?string $subscriptionId, string $currency, ?int $limit = null): array
    {
        return $this->sweepable($customerId, $subscriptionId, $currency)->when($limit !== null, fn (Builder $q) => $q->limit(max(0, (int) $limit)))->get()->map(fn (InvoiceItem $item) => $this->lineFromItem($item))->all();
    }

    /** @return array<string, mixed> */
    public function lineFromItem(InvoiceItem $item): array
    {
        return [
            'invoice_item_id' => $item->id,
            'price_id' => $item->price_id,
            'product_id' => $item->price_id ? Price::query()->whereKey($item->price_id)->value('product_id') : null,
            'description' => $item->description,
            'quantity' => $item->quantity,
            'unit_amount' => $item->unit_amount,
            'amount' => $item->amount,
            'proration' => $item->proration,
            'discountable' => $item->discountable && ! $item->proration,
            'discount_ids' => $item->discount_ids,
            'tax_rate_ids' => $item->tax_rate_ids,
            'period_start' => $item->period_start,
            'period_end' => $item->period_end,
            'usage' => $item->usage,
        ];
    }

    /**
     * Adds lines to a draft; lines made from invoice items claim those items.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<string> ids of the invoice items claimed
     */
    public function addLines(Invoice $invoice, array $lines): array
    {
        if ($invoice->lines()->count() + count($lines) > self::MAX_LINES) {
            throw BillingException::invalid('An invoice can have at most :max line items.', 'invoice', replace: ['max' => self::MAX_LINES]);
        }

        $claimed = [];

        foreach ($lines as $line) {
            if (! empty($line['invoice_item_id'])) {
                // Claim first, atomically: a concurrent invoice that got the item first keeps it.
                if (InvoiceItem::query()->whereKey($line['invoice_item_id'])->whereNull('invoice_id')->update(['invoice_id' => $invoice->id]) === 0) {
                    continue;
                }

                $claimed[] = $line['invoice_item_id'];
            }

            $invoice->lines()->create($line);
        }

        return $claimed;
    }

    /** @param  list<string>  $ids */
    private function recordClaimed(array $ids): void
    {
        InvoiceItem::query()->whereKey($ids)->get()
            ->each(fn (InvoiceItem $item) => $this->events->record('invoiceitem.updated', $item, ['invoice' => null]));
    }

    /**
     * Discounts that apply to the invoice itself (line-level ones are on the lines).
     *
     * @return Collection<int, Discount>
     */
    public function discountsFor(Invoice $invoice, ?CarbonInterface $at = null): Collection
    {
        if ($invoice->discount_ids !== null) {
            $found = Discount::query()->with('coupon')->whereIn('id', $invoice->discount_ids)->get()->keyBy('id');

            return collect($invoice->discount_ids)->map(fn (string $id) => $found[$id] ?? null)->filter()->values();
        }

        $active = Discount::query()->with('coupon')->activeAt($at ?? now())->where('customer_id', $invoice->customer_id)
            ->whereNull('subscription_item_id')->whereNull('invoice_id')->whereNull('invoice_item_id')->oldest('start')->get();

        // A subscription's own discount wins over the customer's.
        $own = $active->where('subscription_id', $invoice->subscription_id)->whereNotNull('subscription_id');

        return $own->isNotEmpty() ? $own->values() : $active->whereNull('subscription_id')->values();
    }

    /**
     * How the customer balance changes an invoice total. Positive balance = customer owes us, negative = credit.
     *
     * @return array{amount_due: int, ending: int}
     */
    public function balanceEffect(int $total, int $starting): array
    {
        if ($total < 0) {
            // A net credit (e.g. a downgrade proration) goes to the customer's balance.
            return ['amount_due' => 0, 'ending' => $starting + $total];
        }

        if ($starting > 0) {
            return ['amount_due' => $total + $starting, 'ending' => 0];
        }

        $applied = -min(-$starting, $total);

        return ['amount_due' => $total + $applied, 'ending' => $starting - $applied];
    }

    /** @return list<string> */
    public function defaultTaxRates(?Subscription $subscription, ?Customer $customer): array
    {
        $own = $this->ids($subscription?->getAttribute('default_tax_rates'));

        return $own ?: $this->ids($customer?->getAttribute('default_tax_rates'));
    }

    /** @return list<string> */
    public function ids(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    public function isTaxExempt(?Customer $customer): bool
    {
        return ! in_array($customer?->tax_exempt, [null, 'none'], true);
    }

    /** @return array<string, mixed> */
    public function calculatorLine(InvoiceLineItem $line): array
    {
        return [
            'amount' => $line->amount,
            'price_id' => $line->price_id,
            'product_id' => $line->product_id,
            'discountable' => $line->discountable,
            'discount_ids' => $line->discount_ids,
            'tax_rate_ids' => $line->tax_rate_ids,
            'pretax_credit' => $line->pretaxCreditAmount(),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function resolveTaxRates(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $found = TaxRate::query()->whereIn('id', $ids)->get();

        foreach ($ids as $id) {
            $rate = $found->firstWhere('id', $id) ?? throw BillingException::noSuch("No such tax rate: ':id'", 'tax_rates', replace: ['id' => $id]);
            $rate->assertUsable();
        }

        return $ids;
    }

    public function assertCurrency(Customer $customer, string $currency): void
    {
        if ($customer->currency !== null && $customer->currency !== strtolower($currency)) {
            throw new BillingException("The customer's currency is :customerCurrency; an invoice in :currency cannot be created for them.", param: 'currency', errorCode: 'currency_mismatch', replace: ['customerCurrency' => $customer->currency, 'currency' => $currency]);
        }
    }

    /**
     * @param  list<array{coupon?: string, promotion_code?: string, discount?: string}>  $specs
     */
    private function setDiscounts(Invoice $invoice, array $specs): void
    {
        $previous = Discount::query()->where('invoice_id', $invoice->id)->pluck('id')->all();
        $ids = [];

        foreach ($specs as $spec) {
            if (! empty($spec['discount'])) {
                $ids[] = Discount::query()->find($spec['discount'])?->id ?? throw BillingException::noSuch("No such discount: ':id'", 'discounts', replace: ['id' => $spec['discount']]);

                continue;
            }

            $source = $this->discounts->resolve($spec['coupon'] ?? null, $spec['promotion_code'] ?? null);
            $ids[] = $this->discounts->redeem($source, $invoice->customer, null, [
                'invoice_id' => $invoice->id,
                'currency' => $invoice->currency,
                'first_invoice_subtotal' => (int) $invoice->lines()->sum('amount'),
            ])->id;
        }

        foreach (array_diff($previous, $ids) as $old) {
            $this->discounts->end(Discount::query()->findOrFail($old));
        }

        $invoice->update(['discount_ids' => $ids]);
    }

    /** @return list<string> */
    private function itemDiscountIds(SubscriptionItem $item, CarbonInterface $at): array
    {
        // An item that is not stored (a pending update's proposal) has no discounts of its own.
        if ($item->id === null) {
            return [];
        }

        return Discount::query()->activeAt($at)->where('subscription_item_id', $item->id)->pluck('id')->all();
    }

    private function sweepable(string $customerId, ?string $subscriptionId, ?string $currency): Builder
    {
        return InvoiceItem::query()
            ->where('customer_id', $customerId)
            ->whereNull('invoice_id')
            ->when($currency, fn (Builder $q) => $q->where('currency', $currency))
            ->when(
                $subscriptionId,
                fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('subscription_id', $subscriptionId)->orWhereNull('subscription_id')),
                fn (Builder $q) => $q->whereNull('subscription_id'),
            )
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /** Paid at finalize (nothing due) or by the last payment. */
    private function settle(Invoice $invoice, ?CarbonImmutable $paidAt = null, bool $outOfBand = false, int $overpaid = 0, bool $announcePayment = false): void
    {
        $invoice->update([
            'status' => InvoiceStatus::Paid,
            'amount_remaining' => 0,
            'amount_overpaid' => $overpaid,
            'attempted' => true,
            'auto_advance' => false,
            'next_payment_attempt' => null,
            'paid_out_of_band' => $outOfBand,
            'paid_at' => $paidAt ?? now(),
        ]);

        $announcePayment && $this->events->record('invoice.payment_succeeded', $invoice);

        // Paid another way: an open provider payment must not be able to collect a second time.
        $this->cancelOpenPayments($invoice);
        $this->events->record('invoice.paid', $invoice);
        $overpaid > 0 && $this->events->record('invoice.overpaid', $invoice);

        // Only its first invoice activates an incomplete subscription, not a manual invoice attached to it.
        $subscription = $invoice->subscription;

        if ($subscription && ($subscription->status !== SubscriptionStatus::Incomplete || $subscription->latest_invoice_id === $invoice->id)) {
            $this->lifecycle->recover($subscription);
        }

        app(PendingUpdateService::class)->invoicePaid($invoice);
    }

    /** One the merchant reported under its own provider reference is this money: it stays open so its return or a lookup settles it. */
    private function cancelOpenPayments(Invoice $invoice): void
    {
        Payment::query()->where('invoice_id', $invoice->id)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::RequiresAction])
            ->where(fn ($q) => $q->whereNull('provider_reference')->orWhereNotIn('provider_reference', $invoice->invoicePayments()->whereNotNull('reference')->select('reference')))
            ->get()
            ->each(fn (Payment $payment) => $payment->update(['status' => PaymentStatus::Canceled]));
    }

    private function consumeOnceDiscounts(Invoice $invoice): void
    {
        foreach ($invoice->total_discount_amounts ?? [] as $entry) {
            $discount = Discount::query()->with('coupon')->find($entry['discount']);

            if ($discount && $entry['amount'] > 0 && $discount->coupon->duration === CouponDuration::Once) {
                $this->discounts->end($discount);
            }
        }
    }

    private function lock(Invoice $invoice): Invoice
    {
        return Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
    }

    private function assertNumberFree(string $number): void
    {
        if (Invoice::query()->where('number', $number)->exists()) {
            throw new BillingException("The invoice number ':number' is already in use.", param: 'number', errorCode: 'invoice_number_conflict', replace: ['number' => $number]);
        }
    }

    /** Gap-free because the counter is bumped inside the finalize transaction. */
    private function nextNumber(): string
    {
        $prefix = BillingSettings::current()->invoice_prefix
            ?? app(BillingContext::class)->account()->settings['invoice_prefix']
            ?? config('billing.invoice_number_prefix');

        do {
            $number = sprintf('%s-%06d', $prefix, Sequences::next('invoice'));
        } while (Invoice::query()->where('number', $number)->exists());

        return $number;
    }

    public static function newPreviewId(): string
    {
        return 'upcoming_in_'.strtolower((string) Str::ulid());
    }
}
