<?php

namespace App\Models;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class TaxRate extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'txr';

    protected function casts(): array
    {
        return [
            'percentage' => 'decimal:4',
            'inclusive' => 'boolean',
            'active' => 'boolean',
            'automatic' => 'boolean',
            'metadata' => 'array',
        ];
    }

    /** Archived rates cannot be attached to anything new; existing attachments keep working. */
    public function assertUsable(): void
    {
        if (! $this->active) {
            throw BillingException::invalid("The tax rate ':id' is inactive.", 'tax_rates', replace: ['id' => $this->id]);
        }
    }
}
