<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class InvoiceLineItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'il';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'discount_amount' => 'integer',
            'tax_amount' => 'integer',
            'proration' => 'boolean',
            'discountable' => 'boolean',
            'discount_ids' => 'array',
            'discount_amounts' => 'array',
            'tax_rate_ids' => 'array',
            'taxes' => 'array',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** What the customer owes for this line: price, less discounts, plus exclusive tax. */
    public function total(): int
    {
        return $this->amount - $this->discount_amount + $this->tax_amount;
    }
}
