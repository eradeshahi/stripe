<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class MeterEvent extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'mev';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'timestamp' => 'immutable_datetime',
            'bucket_start' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function billingMeter(): BelongsTo
    {
        return $this->belongsTo(BillingMeter::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
