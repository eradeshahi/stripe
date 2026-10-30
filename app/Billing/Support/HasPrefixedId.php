<?php

namespace App\Billing\Support;

use Illuminate\Support\Str;

/**
 * Stripe-style public ids such as "sub_01jb...". Models declare the prefix via ID_PREFIX.
 */
trait HasPrefixedId
{
    public static function bootHasPrefixedId(): void
    {
        static::creating(function (self $model): void {
            if (! $model->getKey()) {
                $model->setAttribute($model->getKeyName(), static::ID_PREFIX.'_'.strtolower((string) Str::ulid()));
            }
        });
    }

    public function initializeHasPrefixedId(): void
    {
        $this->incrementing = false;
        $this->keyType = 'string';
    }
}
