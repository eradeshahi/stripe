<?php

namespace App\Models;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Invoice extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'in';

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'billing_reason' => BillingReason::class,
            'collection_method' => CollectionMethod::class,
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'subtotal' => 'integer',
            'total_discount_amount' => 'integer',
            'total' => 'integer',
            'starting_balance' => 'integer',
            'ending_balance' => 'integer',
            'amount_due' => 'integer',
            'amount_paid' => 'integer',
            'amount_remaining' => 'integer',
            'due_date' => 'immutable_datetime',
            'attempt_count' => 'integer',
            'next_payment_attempt' => 'immutable_datetime',
            'paid_out_of_band' => 'boolean',
            'finalized_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'marked_uncollectible_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLineItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isOpen(): bool
    {
        return $this->status === InvoiceStatus::Open;
    }
}
