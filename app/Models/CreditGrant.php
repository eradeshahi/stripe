<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class CreditGrant extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'credgr';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'priority' => 'integer',
            'effective_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CreditBalanceTransaction::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(now());
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /** Usable on invoices right now: effective, and neither voided nor expired. */
    public function isAvailable(): bool
    {
        return ! $this->isVoided() && ! $this->isExpired() && $this->effective_at->lessThanOrEqualTo(now());
    }

    /** Whether the grant's scope reaches a line: 'metered' only metered usage, 'all' every line. */
    public function covers(bool $meteredLine): bool
    {
        return $this->scope === 'all' || $meteredLine;
    }
}
