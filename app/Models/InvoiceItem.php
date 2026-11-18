<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-off charge or credit. Pending (invoice_id null) until it is swept into an invoice.
 */
#[Unguarded]
class InvoiceItem extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'ii';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'proration' => 'boolean',
            'discountable' => 'boolean',
            'discount_ids' => 'array',
            'tax_rate_ids' => 'array',
            'usage' => 'array',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
