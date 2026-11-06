<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class CreditBalanceTransaction extends Model
{
    use BelongsToAccount, HasPrefixedId;

    // Stripe uses cbtxn_, which this platform already gives customer balance transactions.
    public const ID_PREFIX = 'credtxn';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'effective_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function creditGrant(): BelongsTo
    {
        return $this->belongsTo(CreditGrant::class);
    }
}
