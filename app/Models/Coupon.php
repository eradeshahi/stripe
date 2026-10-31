<?php

namespace App\Models;

use App\Billing\Enums\CouponDuration;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/** The primary key is internal; the public coupon id is `public_id`. */
#[Unguarded]
class Coupon extends Model
{
    use BelongsToAccount, HasPrefixedId, SoftDeletes;

    public const ID_PREFIX = 'coupon';

    protected $attributes = ['times_redeemed' => 0];

    protected static function booted(): void
    {
        static::creating(function (self $coupon): void {
            $coupon->public_id ??= Str::random(8);
        });
    }

    protected function casts(): array
    {
        return [
            'percent_off' => 'float',
            'amount_off' => 'integer',
            'duration' => CouponDuration::class,
            'duration_in_months' => 'integer',
            'max_redemptions' => 'integer',
            'times_redeemed' => 'integer',
            'redeem_by' => 'immutable_datetime',
            'applies_to_products' => 'array',
            'metadata' => 'array',
        ];
    }

    public static function findPublic(string $publicId, bool $withTrashed = false): ?self
    {
        return self::query()
            ->when($withTrashed, fn ($q) => $q->withTrashed())
            ->where('public_id', $publicId)
            ->first();
    }

    public function isExpired(): bool
    {
        return $this->redeem_by !== null && ! $this->redeem_by->isFuture();
    }

    public function isExhausted(): bool
    {
        return $this->max_redemptions !== null && $this->times_redeemed >= $this->max_redemptions;
    }

    /** Computed, never stored: valid -> invalid is one-way. */
    public function isRedeemable(): bool
    {
        return ! $this->trashed() && ! $this->isExpired() && ! $this->isExhausted();
    }

    public function appliesToProduct(?string $productId): bool
    {
        $products = $this->applies_to_products;

        return empty($products) || ($productId !== null && in_array($productId, $products, true));
    }

    /**
     * Discount for a positive subtotal in the invoice's currency; never more than the subtotal.
     */
    public function discountFor(int $subtotal, string $currency): int
    {
        if ($subtotal <= 0) {
            return 0;
        }

        if ($this->percent_off !== null) {
            return min($subtotal, (int) bcdiv(bcadd(bcmul((string) $subtotal, (string) (int) round($this->percent_off * 100)), '5000'), '10000', 0));
        }

        if ($this->amount_off !== null && strcasecmp((string) $this->currency, $currency) === 0) {
            return min($subtotal, $this->amount_off);
        }

        return 0;
    }
}
