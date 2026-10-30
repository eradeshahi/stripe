<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class BillingMeter extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'mtr';

    protected function casts(): array
    {
        return ['deactivated_at' => 'immutable_datetime'];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function events(): HasMany
    {
        return $this->hasMany(MeterEvent::class);
    }
}
