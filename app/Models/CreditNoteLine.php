<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class CreditNoteLine extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'cnli';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'discount_amount' => 'integer',
            'tax_amount' => 'integer',
            'pretax_credit_amounts' => 'array',
            'tax_rate_ids' => 'array',
            'taxes' => 'array',
        ];
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }
}
