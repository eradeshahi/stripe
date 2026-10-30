<?php

namespace App\Models;

use App\Billing\Enums\CouponDuration;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class Coupon extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'coupon';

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
            'valid' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function isRedeemable(): bool
    {
        return $this->valid
            && ($this->max_redemptions === null || $this->times_redeemed < $this->max_redemptions)
            && ($this->redeem_by === null || $this->redeem_by->isFuture());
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
            return min($subtotal, (int) round($subtotal * $this->percent_off / 100));
        }

        if ($this->amount_off !== null && strcasecmp((string) $this->currency, $currency) === 0) {
            return min($subtotal, $this->amount_off);
        }

        return 0;
    }
}
