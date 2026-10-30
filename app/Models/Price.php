<?php

namespace App\Models;

use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\UsageType;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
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
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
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
