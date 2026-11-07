<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class CreditNote extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'cn';

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer',
            'discount_amount' => 'integer',
            'discount_amounts' => 'array',
            'pretax_credit_amounts' => 'array',
            'total_taxes' => 'array',
            'tax' => 'integer',
            'total' => 'integer',
            'pre_payment_amount' => 'integer',
            'post_payment_amount' => 'integer',
            'credit_amount' => 'integer',
            'out_of_band_amount' => 'integer',
            'refunds' => 'array',
            'effective_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CreditNoteLine::class);
    }

    public function hostedUrl(): ?string
    {
        return $this->hosted_token ? url('/cn/'.$this->hosted_token) : null;
    }

    public function pdfUrl(): ?string
    {
        return $this->hosted_token ? url('/cn/'.$this->hosted_token.'/pdf') : null;
    }
}
