<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A feature a customer currently has access to. Rows are maintained by EntitlementService, never written directly. */
#[Unguarded]
class ActiveEntitlement extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'ent';

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function feature(): BelongsTo
    {
        return $this->belongsTo(Feature::class);
    }
}
