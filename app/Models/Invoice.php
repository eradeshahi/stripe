<?php

namespace App\Models;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonImmutable;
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
            'calculation_version' => 'integer',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'subtotal' => 'integer',
            'subtotal_excluding_tax' => 'integer',
            'total_discount_amount' => 'integer',
            'total_discount_amounts' => 'array',
            'total_taxes' => 'array',
            'total_pretax_credit_amounts' => 'array',
            'tax' => 'integer',
            'total' => 'integer',
            'total_excluding_tax' => 'integer',
            'starting_balance' => 'integer',
            'ending_balance' => 'integer',
            'amount_due' => 'integer',
            'amount_paid' => 'integer',
            'amount_remaining' => 'integer',
            'amount_overpaid' => 'integer',
            'amount_paid_out_of_band' => 'integer',
            'pre_payment_credit_notes_amount' => 'integer',
            'post_payment_credit_notes_amount' => 'integer',
            'due_date' => 'immutable_datetime',
            'days_until_due' => 'integer',
            'attempt_count' => 'integer',
            'attempted' => 'boolean',
            'auto_advance' => 'boolean',
            'next_payment_attempt' => 'immutable_datetime',
            'payment_request_count' => 'integer',
            'next_payment_request_at' => 'immutable_datetime',
            'grace_ends_at' => 'immutable_datetime',
            'dunning_started_at' => 'immutable_datetime',
            'dunning_ended_at' => 'immutable_datetime',
            'access_cutoff_at' => 'immutable_datetime',
            'automatically_finalizes_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
            'paid_out_of_band' => 'boolean',
            'finalized_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'marked_uncollectible_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'will_be_due_sent_at' => 'immutable_datetime',
            'hosted_link_renewed_at' => 'immutable_datetime',
            'held_at' => 'immutable_datetime',
            'collection_paused_at' => 'immutable_datetime',
            'default_tax_rates' => 'array',
            'discount_ids' => 'array',
            'custom_fields' => 'array',
            'customer_address' => 'array',
            'last_payment_error' => 'array',
            'automatic_tax_enabled' => 'boolean',
            'last_finalization_error' => 'array',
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

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoicePayments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function isOpen(): bool
    {
        return $this->status === InvoiceStatus::Open;
    }

    public function isPreview(): bool
    {
        return str_starts_with((string) $this->id, 'upcoming_in_');
    }

    /**
     * The hosted link lasts 30 days past the due date (or its last renewal), at most 120 days past finalization or
     * renewal, but never ends before the invoice is due. Sending or mailing the invoice again renews it.
     */
    public function hostedLinkExpiresAt(): CarbonImmutable
    {
        $anchor = $this->hosted_link_renewed_at ?? $this->finalized_at ?? CarbonImmutable::now();
        $due = $this->due_date ?? $anchor;

        return $due->max($anchor)->addDays(30)->min($anchor->addDays(120)->max($due));
    }

    public function hostedUrl(): ?string
    {
        return $this->hosted_token ? url('/i/'.$this->hosted_token) : null;
    }

    public function pdfUrl(): ?string
    {
        return $this->hosted_token ? url('/i/'.$this->hosted_token.'/pdf') : null;
    }
}
