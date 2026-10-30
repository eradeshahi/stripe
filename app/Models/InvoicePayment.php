<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ledger row behind invoice.amount_paid: one per reported payment. */
#[Unguarded]
class InvoicePayment extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'inpay';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'out_of_band' => 'boolean',
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
