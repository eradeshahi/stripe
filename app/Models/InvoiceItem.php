<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * A pending charge or credit (e.g. a proration) waiting to be swept into the next invoice.
 */
#[Unguarded]
class InvoiceItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'ii';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'proration' => 'boolean',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }
}
