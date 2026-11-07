<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Unguarded]
class PaymentLinkItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'li';

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'adjustable_quantity' => 'array', 'tax_rates' => 'array', 'position' => 'integer'];
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(PaymentLink::class, 'payment_link_id');
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(Price::class);
    }
}
