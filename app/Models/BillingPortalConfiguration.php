<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class BillingPortalConfiguration extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'bpc';

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'default_flag' => 'boolean',
            'business_profile' => 'array',
            'features' => 'array',
            'metadata' => 'array',
        ];
    }

    public function isDefault(): bool
    {
        return (bool) $this->default_flag;
    }

    /** @return array<string, mixed> */
    public function feature(string $name): array
    {
        return $this->features[$name] ?? [];
    }

    public function featureEnabled(string $name): bool
    {
        return (bool) ($this->features[$name]['enabled'] ?? false);
    }
}
