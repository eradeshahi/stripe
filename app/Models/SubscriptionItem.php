<?php

namespace App\Models;

use App\Billing\Services\UsageAggregator;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class SubscriptionItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'si';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'tax_rates' => 'array',
            'usage_from' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(Price::class);
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    /**
     * Aggregated usage in [$start, $end): "increment" records add up, a later "set" replaces the running total.
     */
    public function usageBetween(CarbonImmutable $start, CarbonImmutable $end): int
    {
        return app(UsageAggregator::class)->quantityFor($this, $start, $end);
    }
}
