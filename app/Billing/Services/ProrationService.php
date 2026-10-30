<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Period;
use App\Billing\Support\PriceCalculator;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;

/**
 * Per-second proration lines for subscription changes. Lines are pending invoice items that the next
 * invoice sweeps in; metered prices are never prorated.
 */
class ProrationService
{
    public function __construct(
        private readonly DiscountService $discounts,
        private readonly InvoiceService $invoices,
    ) {}

    /** proration_date must fall inside the current period. */
    public function date(Subscription $subscription, ?int $timestamp): CarbonImmutable
    {
        $at = $timestamp !== null ? CarbonImmutable::createFromTimestampUTC($timestamp) : CarbonImmutable::now();

        if ($at->lessThan($subscription->current_period_start) || $at->greaterThan($subscription->current_period_end)) {
            if ($timestamp === null) {
                return $at->lessThan($subscription->current_period_start) ? $subscription->current_period_start : $subscription->current_period_end;
            }

            throw BillingException::invalid('proration_date must be within the current billing period.', 'proration_date');
        }

        return $at;
    }

    /**
     * Credits what changed away and debits what changed in, both for the time left from $at.
     *
     * @param  array<string, array{price: Price, quantity: int}>  $before  keyed by subscription item id
     * @param  array<string, array{price: Price, quantity: int}>  $after
     */
    public function changes(Subscription $subscription, array $before, array $after, CarbonImmutable $at, ?Period $period = null, array $metadata = []): void
    {
        $period ??= new Period($subscription->current_period_start, $subscription->current_period_end);
        $old = $this->discountedAmounts($subscription, $before);
        $new = $this->discountedAmounts($subscription, $after);

        foreach ($before as $key => $line) {
            $unchanged = isset($after[$key]) && $after[$key]['price']->id === $line['price']->id && $after[$key]['quantity'] === $line['quantity'];

            if (! $unchanged && ! $line['price']->isMetered()) {
                $this->line($subscription, $key, $line, -$this->share($old[$key], $period, $at), $at, $period, credit: true, metadata: $metadata);
            }
        }

        foreach ($after as $key => $line) {
            $unchanged = isset($before[$key]) && $before[$key]['price']->id === $line['price']->id && $before[$key]['quantity'] === $line['quantity'];

            if (! $unchanged && ! $line['price']->isMetered()) {
                $this->line($subscription, $key, $line, $this->share($new[$key], $period, $at), $at, $period, credit: false, metadata: $metadata);
            }
        }
    }

    /**
     * Credit for the unused rest of the current period (cancel with prorate, anchor reset, cancel_at).
     *
     * @param  array<string, array{price: Price, quantity: int}>  $lines
     */
    public function creditRemaining(Subscription $subscription, array $lines, CarbonImmutable $at, array $metadata = [], ?Period $period = null): void
    {
        $this->changes($subscription, $lines, [], $at, $period, $metadata);
    }

    /** @return array<string, array{price: Price, quantity: int, tax_rates: ?array}> keyed by subscription item id */
    public function linesOf(Subscription $subscription): array
    {
        return $subscription->items
            ->mapWithKeys(fn (SubscriptionItem $i) => [$i->id => ['price' => $i->price, 'quantity' => (int) ($i->quantity ?? 0), 'tax_rates' => $i->tax_rates]])
            ->all();
    }

    /**
     * Charge for the part of a period that is left from $at (stub periods, resume).
     *
     * @param  array<string, array{price: Price, quantity: int}>  $lines
     */
    public function stub(Subscription $subscription, array $lines, CarbonImmutable $at, Period $fullPeriod, Period $billed): void
    {
        $amounts = $this->discountedAmounts($subscription, $lines);

        foreach ($lines as $key => $line) {
            if (! $line['price']->isMetered()) {
                $this->line($subscription, $key, $line, $this->share($amounts[$key], $fullPeriod, $at), $at, $billed, credit: false);
            }
        }
    }

    /**
     * Net period amount of each line after the active discount (Stripe prorates on the discounted amount).
     *
     * @param  array<string, array{price: Price, quantity: int}>  $lines
     * @return array<string, int>
     */
    public function discountedAmounts(Subscription $subscription, array $lines): array
    {
        $gross = [];
        $input = [];

        foreach ($lines as $key => $line) {
            $gross[$key] = $line['price']->isMetered() ? 0 : $line['price']->amountForQuantity($line['quantity']);
            $input[$key] = ['amount' => $gross[$key], 'product_id' => $line['price']->product_id];
        }

        if ($input === []) {
            return $gross;
        }

        $itemDiscounts = Discount::query()->with('coupon')->activeAt(now())
            ->whereIn('subscription_item_id', array_keys($lines))->oldest('start')->get()->groupBy('subscription_item_id');

        foreach ($input as $key => $row) {
            $own = $itemDiscounts->get($key);

            if ($own && $gross[$key] > 0) {
                $applied = $this->discounts->allocateAll([$key => $row], $own, $subscription->currency)['lines'][$key];
                $gross[$key] -= array_sum(array_column($applied, 'amount'));
                $input[$key]['amount'] = $gross[$key];
            }
        }

        $shared = $this->invoices->discountsFor(new Invoice(['customer_id' => $subscription->customer_id, 'subscription_id' => $subscription->id]));

        if ($shared->isEmpty()) {
            return $gross;
        }

        foreach ($this->discounts->allocateAll($input, $shared, $subscription->currency)['lines'] as $key => $applied) {
            $gross[$key] -= array_sum(array_column($applied, 'amount'));
        }

        return $gross;
    }

    public function share(int $amount, Period $period, CarbonImmutable $at): int
    {
        $remaining = max(0, min($period->seconds(), (int) $at->diffInSeconds($period->end, false)));

        return PriceCalculator::round(bcdiv(bcmul((string) $amount, (string) $remaining, 12), (string) $period->seconds(), 12));
    }

    /** @param  array{price: Price, quantity: int}  $line */
    private function line(Subscription $subscription, string $itemId, array $line, int $amount, CarbonImmutable $at, Period $period, bool $credit, array $metadata = []): void
    {
        if ($amount === 0) {
            return;
        }

        $name = $line['price']->product->name;

        InvoiceItem::create([
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'subscription_item_id' => SubscriptionItem::query()->whereKey($itemId)->exists() ? $itemId : null,
            'price_id' => $line['price']->id,
            'tax_rate_ids' => ($line['tax_rates'] ?? null) ?: null,
            'description' => ($credit ? 'Unused time on ' : 'Remaining time on ')."{$line['quantity']} × {$name} after {$at->format('j M Y')}",
            'quantity' => 1,
            'unit_amount' => $amount,
            'amount' => $amount,
            'currency' => $subscription->currency,
            'proration' => true,
            'discountable' => false,
            'period_start' => $at,
            'period_end' => $period->end,
            'metadata' => $metadata ?: null,
        ]);
    }
}
