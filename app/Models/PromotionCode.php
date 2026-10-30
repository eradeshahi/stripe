<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class PromotionCode extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'promo';

    protected $attributes = ['active_flag' => true, 'times_redeemed' => 0, 'first_time_transaction' => false];

    protected static function booted(): void
    {
        static::saving(function (self $code): void {
            $code->code_normalized = strtolower($code->code);
        });
    }

    protected function casts(): array
    {
        return [
            'active_flag' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'max_redemptions' => 'integer',
            'times_redeemed' => 'integer',
            'first_time_transaction' => 'boolean',
            'minimum_amount' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class)->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    public function isExhausted(): bool
    {
        return $this->max_redemptions !== null && $this->times_redeemed >= $this->max_redemptions;
    }

    /** Everything except the user-controlled flag. */
    public function isUsable(): bool
    {
        return $this->coupon->isRedeemable() && ! $this->isExpired() && ! $this->isExhausted();
    }

    public function isActive(): bool
    {
        return $this->active_flag && $this->isUsable();
    }

    public function scopeActive(Builder $query, bool $active = true): void
    {
        $query->where(function (Builder $q): void {
            $q->where('promotion_codes.active_flag', true)
                ->where(fn ($e) => $e->whereNull('promotion_codes.expires_at')->orWhere('promotion_codes.expires_at', '>', now()))
                ->where(fn ($e) => $e->whereNull('promotion_codes.max_redemptions')->orWhereColumn('promotion_codes.times_redeemed', '<', 'promotion_codes.max_redemptions'))
                ->whereHas('coupon', fn ($c) => $c->whereNull('coupons.deleted_at')
                    ->where(fn ($e) => $e->whereNull('coupons.redeem_by')->orWhere('coupons.redeem_by', '>', now()))
                    ->where(fn ($e) => $e->whereNull('coupons.max_redemptions')->orWhereColumn('coupons.times_redeemed', '<', 'coupons.max_redemptions')));
        }, boolean: $active ? 'and' : 'and not');
    }
}
