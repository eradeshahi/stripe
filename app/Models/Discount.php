<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Unguarded]
class Discount extends Model
{
    use BelongsToAccount, HasPrefixedId, SoftDeletes;

    public const ID_PREFIX = 'di';

    protected function casts(): array
    {
        return [
            'start' => 'immutable_datetime',
            'end' => 'immutable_datetime',
        ];
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class)->withTrashed();
    }

    public function promotionCode(): BelongsTo
    {
        return $this->belongsTo(PromotionCode::class);
    }

    public function scopeActiveAt(Builder $query, CarbonInterface $at): void
    {
        $query->where('start', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('end')->orWhere('end', '>', $at));
    }

    /** Customer-level: the owner column is the only target set. */
    public function scopeCustomerLevel(Builder $query): void
    {
        $query->whereNull('subscription_id')->whereNull('subscription_item_id')
            ->whereNull('invoice_id')->whereNull('invoice_item_id');
    }

    /** Subscription-level (not item-level). */
    public function scopeSubscriptionLevel(Builder $query): void
    {
        $query->whereNotNull('subscription_id')->whereNull('subscription_item_id');
    }

    /** Customer or subscription level: the only ones that emit customer.discount.* events. */
    public function isOwnerLevel(): bool
    {
        return $this->subscription_item_id === null && $this->invoice_id === null && $this->invoice_item_id === null;
    }
}
