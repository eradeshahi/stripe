<?php

namespace App\Models;

use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\UsageType;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use App\Billing\Support\PriceCalculator;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class Price extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'price';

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
        ];
    }

    public function amountForQuantity(int $quantity): int
    {
        return PriceCalculator::amount($this, $quantity);
    }

    /** Archived prices, and prices of archived products, cannot be put on anything new. */
    public function assertUsable(): void
    {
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
