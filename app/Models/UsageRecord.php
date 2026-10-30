<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class UsageRecord extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'mbur';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'timestamp' => 'immutable_datetime',
        ];
    }

    public function subscriptionItem(): BelongsTo
    {
        return $this->belongsTo(SubscriptionItem::class);
    }
}
