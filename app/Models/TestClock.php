<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class TestClock extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'clock';

    protected function casts(): array
    {
        return [
            'frozen_time' => 'immutable_datetime',
            'advancing_to' => 'immutable_datetime',
            'deletes_after' => 'immutable_datetime',
        ];
    }

    /** An advance runs synchronously within one request; one still 'advancing' after this long was killed. */
    public const ADVANCE_TIMEOUT_MINUTES = 15;

    public function advanceInterrupted(): bool
    {
        return $this->status === 'advancing' && $this->updated_at?->lessThanOrEqualTo(now()->subMinutes(self::ADVANCE_TIMEOUT_MINUTES)) === true;
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'test_clock_id')->withTrashed();
    }
}
