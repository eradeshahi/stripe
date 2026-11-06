<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/** What automatic tax charges in a country (or one of its states): a rate and the name shown on invoices. */
#[Unguarded]
class TaxRule extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'taxrule';

    protected function casts(): array
    {
        return [
            'percentage' => 'decimal:4',
            'active' => 'boolean',
        ];
    }
}
