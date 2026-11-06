<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class CheckoutSessionItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'li';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'adjustable_quantity' => 'array',
            'unit_amount' => 'integer',
            'amount_subtotal' => 'integer',
            'amount_discount' => 'integer',
            'amount_tax' => 'integer',
            'amount_total' => 'integer',
            'recurring' => 'boolean',
            'tax_rates' => 'array',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CheckoutSession::class, 'checkout_session_id');
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(Price::class);
    }
}
