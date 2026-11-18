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
            'exempt_amount' => 'integer',
            'discount_amount' => 'integer',
            'tax_amount' => 'integer',
            'proration' => 'boolean',
            'discountable' => 'boolean',
            'discount_ids' => 'array',
            'discount_amounts' => 'array',
            'tax_rate_ids' => 'array',
            'taxes' => 'array',
            'pretax_credit_amounts' => 'array',
            'usage' => 'array',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** The line amount a tax-exempt customer is charged: inclusive tax is taken off. */
    public function chargedAmount(): int
    {
        return $this->amount - (int) $this->exempt_amount;
    }

    /** Credit grants applied to the line at finalization (before tax). */
    public function pretaxCreditAmount(): int
    {
        return (int) array_sum(array_column($this->pretax_credit_amounts ?? [], 'amount'));
    }

    /** What the customer owes for this line: price, less discounts and credits, plus exclusive tax. */
    public function total(): int
    {
        return $this->chargedAmount() - $this->discount_amount - $this->pretaxCreditAmount() + $this->tax_amount;
    }
}
