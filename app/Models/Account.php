<?php

namespace App\Models;

use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Account extends Model
{
    use HasPrefixedId;

    public const ID_PREFIX = 'acct';

    protected $attributes = [
        'locale' => 'en',
        'timezone' => 'UTC',
        'persian_digits' => true,
        'irr_display' => 'irr',
        'live_enabled' => true,
        'self_service' => false,
    ];

    protected function casts(): array
    {
        return [
            'persian_digits' => 'boolean',
            'settings' => 'array',
            'metadata' => 'array',
            'live_enabled' => 'boolean',
            'self_service' => 'boolean',
            'live_requested_at' => 'datetime',
            'live_approved_at' => 'datetime',
            'suspended_at' => 'datetime',
            'sandbox_reset_at' => 'datetime',
            'sandbox_schedule_from' => 'datetime',
        ];
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }
}
