<?php

namespace App\Models;

use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\UsageType;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use App\Billing\Support\PriceCalculator;
use App\Billing\Support\QuoteTerms;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class Price extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'price';

    public const AGGREGATE_USAGE = ['sum', 'last_during_period', 'last_ever', 'max'];

    protected function casts(): array
    {
        return [
            'unit_amount' => 'integer',
            'recurring_interval' => RecurringInterval::class,
            'recurring_interval_count' => 'integer',
            'usage_type' => UsageType::class,
            'active' => 'boolean',
            'metadata' => 'array',
            'tiers' => 'array',
            'transform_quantity' => 'array',
            'currency_options' => 'array',
        ];
    }

    /** @param  ?string  $currency  the currency being billed; null = the price's own */
    public function amountForQuantity(int $quantity, ?string $currency = null): int
    {
        return PriceCalculator::amount($this->billedIn($currency), $quantity);
    }

    public function supportsCurrency(string $currency): bool
    {
        $currency = strtolower($currency);

        return $currency === $this->currency || isset($this->currency_options[$currency]);
    }

    /** @return list<string> the default currency first */
    public function currencies(): array
    {
        return [$this->currency, ...array_keys($this->currency_options ?? [])];
    }

    public function assertCurrency(string $currency, string $param): void
    {
        if (! $this->supportsCurrency($currency)) {
            throw BillingException::invalid(
                'The price :id has no amount in :currency; it supports :currencies.',
                $param,
                replace: ['id' => $this->id, 'currency' => $currency, 'currencies' => implode(', ', $this->currencies())],
            );
        }
    }

    public function taxBehaviorIn(?string $currency): string
    {
        return $this->billedIn($currency)->tax_behavior ?? 'unspecified';
    }

    /**
     * An unsaved copy carrying the amounts of the currency option for $currency (the price itself when that is its
     * default currency). Never save the result.
     */
    public function billedIn(?string $currency): static
    {
        $currency = $currency === null ? null : strtolower($currency);

        if ($currency === null || $currency === $this->currency) {
            return $this;
        }

        $this->assertCurrency($currency, 'currency');
        $option = $this->currency_options[$currency];
        $tiered = $this->billing_scheme === 'tiered';
        $copy = clone $this;

        $copy->setRawAttributes(array_merge($this->getAttributes(), [
            'currency' => $currency,
            'unit_amount' => $tiered ? null : ($option['unit_amount'] ?? null),
            'unit_amount_decimal' => $tiered ? null : ($option['unit_amount_decimal'] ?? null),
            'tiers' => $tiered ? json_encode($option['tiers'] ?? []) : null,
            'tax_behavior' => $option['tax_behavior'] ?? 'unspecified',
        ]), true);

        return $copy;
    }

    /** Archived prices, and prices of archived products, cannot be put on anything new (except a quote that locked them). */
    public function assertUsable(): void
    {
        if (QuoteTerms::covers($this->id)) {
            return;
        }

        if (! $this->active) {
            throw BillingException::invalid('The price specified is inactive. This field only accepts active prices.', 'price');
        }

        if ($this->product && ! $this->product->active) {
            throw BillingException::invalid('The product of the price specified is inactive.', 'price');
        }
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function meter(): BelongsTo
    {
        return $this->belongsTo(BillingMeter::class, 'meter_id');
    }

    public function isRecurring(): bool
    {
        return $this->type === 'recurring';
    }

    public function isMetered(): bool
    {
        return $this->usage_type === UsageType::Metered;
    }

    public function sameIntervalAs(self $other): bool
    {
        return $this->recurring_interval === $other->recurring_interval
            && $this->recurring_interval_count === $other->recurring_interval_count;
    }
}
