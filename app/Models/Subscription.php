<?php

namespace App\Models;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Subscription extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'sub';

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'collection_method' => CollectionMethod::class,
            'days_until_due' => 'integer',
            'billing_cycle_anchor' => 'immutable_datetime',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'trial_start' => 'immutable_datetime',
            'trial_end' => 'immutable_datetime',
            'cancel_at_period_end' => 'boolean',
            'canceled_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(SubscriptionItem::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class);
    }

    public function latestInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'latest_invoice_id');
    }

    /**
     * All items share one interval (enforced on create/update), so any item's price defines it.
     *
     * @return array{RecurringInterval, int}
     */
    public function interval(): array
    {
        $price = $this->items->first()->price;

        return [$price->recurring_interval, $price->recurring_interval_count];
    }

    /**
     * The first anchor-aligned period boundary strictly after $after.
     */
    public function nextPeriodEnd(CarbonImmutable $after): CarbonImmutable
    {
        [$interval, $count] = $this->interval();

        for ($n = 1; ; $n++) {
            $end = $interval->add($this->billing_cycle_anchor, $count * $n);

            if ($end->greaterThan($after)) {
                return $end;
            }
        }
    }
}
