<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class Discount extends Model
{
    use BelongsToAccount, HasPrefixedId;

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
        return $this->belongsTo(Coupon::class);
    }

    public function scopeActiveAt(Builder $query, CarbonInterface $at): void
    {
        $query->where('start', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('end')->orWhere('end', '>', $at));
    }
}
