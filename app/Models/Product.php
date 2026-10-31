<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Product extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'prod';

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'metadata' => 'array',
            'images' => 'array',
            'marketing_features' => 'array',
        ];
    }

    public function prices(): HasMany
    {
        return $this->hasMany(Price::class);
    }

    public function productFeatures(): HasMany
    {
        return $this->hasMany(ProductFeature::class);
    }

    public function defaultPrice(): BelongsTo
    {
        return $this->belongsTo(Price::class, 'default_price_id');
    }
}
