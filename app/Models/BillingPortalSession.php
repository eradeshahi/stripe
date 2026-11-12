<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class BillingPortalSession extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'bps';

    protected $hidden = ['secret_hash', 'access_hash'];

    /** The one-time link; only set on the instance returned by creation, never persisted or put in events. */
    public ?string $url = null;

    protected function casts(): array
    {
        return [
            'flow' => 'array',
            'emailed' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'opened_at' => 'immutable_datetime',
            'access_expires_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function configuration(): BelongsTo
    {
        return $this->belongsTo(BillingPortalConfiguration::class, 'configuration_id');
    }
}
