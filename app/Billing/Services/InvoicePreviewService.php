<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Amount;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Period;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use App\Models\Price;
use App\Models\PromotionCode;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;

/**
 * Builds the invoice a customer or subscription would get next, entirely in memory: no rows, no events,
 * no redemptions and no balance movement.
 */
class InvoicePreviewService
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoiceCalculator $calculator,
        private readonly DiscountService $discounts,
        private readonly BillingContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $params  customer | subscription, currency, invoice_items[], discounts, subscription_details.items[]
     */
    public function preview(array $params): Invoice
    {
        $subscription = isset($params['subscription'])
            ? Subscription::query()->with('customer')->find($params['subscription']) ?? throw BillingException::noSuch("No such subscription: ':id'", 'subscription', replace: ['id' => $params['subscription']])
            : null;

        $customer = isset($params['customer'])
            ? Customer::query()->find($params['customer']) ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $params['customer']])
            : $subscription?->customer;

        if (! $customer) {
            throw BillingException::invalid('Specify a customer or a subscription.', 'customer');
        }

        if ($subscription && $subscription->customer_id !== $customer->id) {
            throw BillingException::invalid('The subscription does not belong to this customer.', 'subscription');
        }

        $newItems = $params['subscription_details']['items'] ?? null;
        $currency = strtolower($params['currency'] ?? $subscription?->currency ?? $customer->currency ?? ($newItems ? (Price::query()->find($newItems[0]['price'] ?? '')?->currency) : null) ?? config('billing.default_currency', 'usd'));
        $this->invoices->assertCurrency($customer, $currency);

        [$lines, $reason, $period, $billedAt] = $this->baseLines($subscription, $newItems, $currency);

        $lines = [
            ...$lines,
            ...$this->invoices->pendingLines($customer->id, $subscription?->id, $currency),
            ...array_map(fn (array $item) => $this->adHocLine($item, $currency), $params['invoice_items'] ?? []),
        ];

        $defaultRates = $this->invoices->defaultTaxRates($subscription, $customer);
        $calculatorLines = array_map(fn (array $line) => $this->invoices->calculatorLine(new InvoiceLineItem($line)), $lines);
        $automaticTax = (bool) ($params['automatic_tax']['enabled'] ?? $subscription?->automatic_tax_enabled ?? false);
        $taxStatus = null;
        $taxRates = $defaultRates;

        if ($automaticTax) {
            ['lines' => $calculatorLines, 'status' => $taxStatus] = app(AutomaticTaxService::class)->apply($calculatorLines, $customer, $currency);
            $taxRates = [];
        }

        $discounts = collect($this->discountList($params, $customer, $subscription, $billedAt));
        $compute = function () use (&$calculatorLines, $discounts, $currency, $taxRates, $customer) {
            return $this->calculator->compute($calculatorLines, $discounts, $currency, $taxRates, $this->invoices->isTaxExempt($customer));
        };
        $result = $compute();

        // Credit grants as finalization would apply them (same plan, nothing consumed), then tax on what they leave.
        $credits = $this->creditEntries($customer, $currency, $lines, $result, $billedAt);

        if ($credits !== []) {
            foreach ($calculatorLines as $i => $line) {
                $calculatorLines[$i]['pretax_credit'] = array_sum(array_column($credits[$i] ?? [], 'amount'));
            }

            $result = $compute();
        }

        $starting = in_array($customer->currency, [null, $currency], true) ? $customer->balance : 0;
        $balance = $this->invoices->balanceEffect($result['total'], $starting);

        $invoice = new Invoice([
            'id' => InvoiceService::newPreviewId(),
            'account_id' => $this->context->accountId(),
            'livemode' => $this->context->livemode(),
            'customer_id' => $customer->id,
            'subscription_id' => $subscription?->id,
            'status' => InvoiceStatus::Draft,
            'billing_reason' => $reason,
            'collection_method' => $subscription?->collection_method ?? CollectionMethod::ChargeAutomatically,
            'currency' => $currency,
            'period_start' => $period?->start,
            'period_end' => $period?->end,
            'subtotal' => $result['subtotal'],
            'subtotal_excluding_tax' => $result['subtotal_excluding_tax'],
            'total_discount_amount' => $result['discount_total'],
            'total_discount_amounts' => $result['discount_amounts'] ?: null,
            'total_taxes' => $result['taxes'] ?: null,
            'tax' => $result['tax'],
            'total' => $result['total'],
            'total_excluding_tax' => $result['total_excluding_tax'],
            'total_pretax_credit_amounts' => array_merge(...$credits ?: [[]]) ?: null,
            'starting_balance' => $starting,
            'ending_balance' => $balance['ending'],
            'amount_due' => $balance['amount_due'],
            'amount_paid' => 0,
            'amount_remaining' => $balance['amount_due'],
            'default_tax_rates' => $defaultRates ?: null,
            'automatic_tax_enabled' => $automaticTax,
            'automatic_tax_status' => $taxStatus,
            'auto_advance' => false,
            'attempted' => false,
            'attempt_count' => 0,
            'customer_email' => $customer->email,
            'customer_name' => $customer->name ?? $customer->business_name,
            'created_at' => now(),
        ]);

        $models = [];

        foreach ($lines as $i => $line) {
            $models[] = new InvoiceLineItem($line + [
                'id' => 'il_tmp_'.($i + 1),
                'invoice_id' => $invoice->id,
                'exempt_amount' => $result['lines'][$i]['exempt_amount'],
                'discount_amount' => $result['lines'][$i]['discount_amount'],
                'discount_amounts' => $result['lines'][$i]['discount_amounts'] ?: null,
                'tax_amount' => $result['lines'][$i]['tax_amount'],
                'taxes' => $result['lines'][$i]['taxes'] ?: null,
                'pretax_credit_amounts' => $credits[$i] ?? null,
            ]);
        }

        return $invoice->setRelation('lines', collect($models))->setRelation('customer', $customer);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $result  the invoice before credits
     * @return array<int, list<array{amount: int, credit_balance_transaction: ?string, type: string}>> per line index
     */
    private function creditEntries(Customer $customer, string $currency, array $lines, array $result, ?CarbonImmutable $at): array
    {
        $models = [];

        foreach ($lines as $i => $line) {
            $models[] = new InvoiceLineItem($line + [
                'id' => (string) $i,
                'exempt_amount' => $result['lines'][$i]['exempt_amount'],
                'discount_amount' => $result['lines'][$i]['discount_amount'],
            ]);
        }

        $entries = [];
        $plan = app(CreditGrantService::class)->previewFor($customer->id, $currency, $models, $result['total'] - $result['tax'], $at);

        foreach ($plan as $take) {
            $entries[(int) $take['line']][] = ['amount' => $take['amount'], 'credit_balance_transaction' => null, 'type' => 'credit_balance_transaction'];
        }

        return $entries;
    }

    /**
     * @param  list<array{price: string, quantity?: int}>|null  $newItems
     * @return array{list<array<string, mixed>>, BillingReason, ?Period, ?CarbonImmutable} the last entry is when the invoice would be billed
     */
    private function baseLines(?Subscription $subscription, ?array $newItems, string $currency): array
    {
        if ($newItems) {
            $now = CarbonImmutable::now();
            $lines = [];
            $end = $now;

            foreach ($newItems as $item) {
                $price = Price::query()->with('product')->find($item['price'] ?? '') ?? throw BillingException::noSuch("No such price: ':id'", 'subscription_details.items', replace: ['id' => $item['price'] ?? '']);
                $price->assertUsable();

                $price->assertCurrency($currency, 'subscription_details.items');

                if (! $price->isRecurring()) {
                    throw BillingException::invalid('Subscription items need recurring prices.', 'subscription_details.items');
                }

                $end = $price->recurring_interval->add($now, $price->recurring_interval_count);

                if ($price->isMetered()) {
                    continue;
                }

                $quantity = (int) ($item['quantity'] ?? 1);
                $amount = $price->amountForQuantity($quantity, $currency);
                $lines[] = [
                    'price_id' => $price->id,
                    'product_id' => $price->product_id,
                    'description' => "{$quantity} × {$price->product->name}",
                    'quantity' => $quantity,
                    'unit_amount' => $quantity > 0 ? (int) round($amount / $quantity) : $amount,
                    'amount' => $amount,
                    'period_start' => $now,
                    'period_end' => $end,
                ];
            }

            return [$lines, BillingReason::SubscriptionCreate, new Period($now, $end), null];
        }

        if (! $subscription) {
            return [[], BillingReason::Upcoming, null, null];
        }

        if (! in_array($subscription->status, SubscriptionStatus::billable(), true)) {
            throw BillingException::state('Only live subscriptions have an upcoming invoice.');
        }

        $current = new Period($subscription->current_period_start, $subscription->current_period_end);
        $trialing = $subscription->status === SubscriptionStatus::Trialing;
        $advance = $subscription->cancel_at_period_end ? null : new Period($current->end, $subscription->nextPeriodEnd($current->end));

        $stub = $trialing && $advance ? $this->invoices->stubOf($subscription, $advance) : null;
        $scheduled = $advance ? $this->nextPhase($subscription, $current) : null;

        return [
            $scheduled ? [
                ...$this->invoices->subscriptionLines($scheduled, $advance, null, fullPeriod: $stub, discountsAt: $current->end),
                ...$this->invoices->subscriptionLines($subscription, null, $trialing ? null : $current, discountsAt: $current->end),
            ] : $this->invoices->subscriptionLines($subscription, $advance, $trialing ? null : $current, fullPeriod: $stub, discountsAt: $current->end),
            BillingReason::Upcoming,
            $advance ?? $current,
            $current->end,
        ];
    }

    /** The subscription as the schedule's next phase will bill it, when that phase starts by the end of this period. */
    private function nextPhase(Subscription $subscription, Period $current): ?Subscription
    {
        $schedule = $subscription->schedule_id ? SubscriptionSchedule::query()->with('phases')->find($subscription->schedule_id) : null;
        $phase = $schedule?->currentPhase();
        $next = $phase?->end_date->lessThanOrEqualTo($current->end) ? $schedule->phases->firstWhere('position', $phase->position + 1) : null;

        if (! $next) {
            return null;
        }

        $live = $subscription->loadMissing('items.price.product')->items->keyBy('price_id');
        $items = collect($next->items)->map(function (array $spec) use ($live): SubscriptionItem {
            $item = $live->has($spec['price']) ? clone $live->get($spec['price']) : new SubscriptionItem(['price_id' => $spec['price']]);
            $item->fill(['quantity' => $spec['quantity'], 'tax_rates' => $spec['tax_rates'] ?: null]);

            return $item->setRelation('price', Price::query()->with('product')->findOrFail($spec['price']));
        });

        return (clone $subscription)->setRelation('items', $items);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function adHocLine(array $item, string $currency): array
    {
        $price = isset($item['price']) ? Price::query()->with('product')->find($item['price']) ?? throw BillingException::noSuch("No such price: ':id'", 'invoice_items', replace: ['id' => $item['price']]) : null;
        $quantity = (int) ($item['quantity'] ?? 1);

        $price?->assertCurrency($currency, 'invoice_items');

        $amount = match (true) {
            isset($item['amount']) => (int) $item['amount'],
            $price !== null => $price->amountForQuantity($quantity, $currency),
            isset($item['unit_amount']) => Amount::mul((int) $item['unit_amount'], $quantity),
            default => throw BillingException::invalid('Each invoice item needs an amount, unit_amount or price.', 'invoice_items'),
        };

        $quantity = isset($item['amount']) ? 1 : $quantity;

        return [
            'price_id' => $price?->id,
            'product_id' => $price?->product_id,
            'description' => $item['description'] ?? $price?->product?->name ?? '',
            'quantity' => $quantity,
            'unit_amount' => $quantity > 0 ? (int) round($amount / $quantity) : $amount,
            'amount' => $amount,
            'discountable' => (bool) ($item['discountable'] ?? $amount > 0),
            'tax_rate_ids' => isset($item['tax_rates']) ? $this->invoices->resolveTaxRates($item['tax_rates']) : null,
            'period_start' => $item['period']['start'] ?? null,
            'period_end' => $item['period']['end'] ?? null,
        ];
    }

    /** @return iterable<Discount> */
    private function discountList(array $params, Customer $customer, ?Subscription $subscription, ?CarbonImmutable $at): iterable
    {
        if (! array_key_exists('discounts', $params)) {
            return $this->invoices->discountsFor(new Invoice(['customer_id' => $customer->id, 'subscription_id' => $subscription?->id]), $at);
        }

        $list = [];

        foreach ($params['discounts'] ?? [] as $i => $spec) {
            if (! empty($spec['discount'])) {
                $list[] = Discount::query()->with('coupon')->find($spec['discount']) ?? throw BillingException::noSuch("No such discount: ':id'", 'discounts', replace: ['id' => $spec['discount']]);

                continue;
            }

            $source = $this->discounts->resolve($spec['coupon'] ?? null, $spec['promotion_code'] ?? null);
            $discount = new Discount(['id' => 'di_preview_'.($i + 1), 'start' => now()]);
            $list[] = $discount->setRelation('coupon', $source instanceof PromotionCode ? $source->coupon : $source);
        }

        return $list;
    }
}
