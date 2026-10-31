<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An entitlements feature (Stripe `entitlements.feature`), attached to products and granted through subscriptions. */
#[Unguarded]
class Feature extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'feat';

    protected function casts(): array
    {
        return ['active' => 'boolean', 'metadata' => 'array'];
    }

    public function productFeatures(): HasMany
    {
        return $this->hasMany(ProductFeature::class);
    }

    public function activeEntitlements(): HasMany
    {
        return $this->hasMany(ActiveEntitlement::class);
    }
}
