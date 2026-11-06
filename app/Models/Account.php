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
    ];

    protected function casts(): array
    {
        return [
            'persian_digits' => 'boolean',
            'settings' => 'array',
            'metadata' => 'array',
        ];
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
