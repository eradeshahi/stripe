<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class QuoteLineItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'li';

    protected function casts(): array
    {
        return [
            'inline_price' => 'boolean',
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount_subtotal' => 'integer',
            'amount_discount' => 'integer',
            'amount_tax' => 'integer',
            'amount_total' => 'integer',
            'recurring' => 'boolean',
        ];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(Price::class);
    }
}
