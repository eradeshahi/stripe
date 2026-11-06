<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Quote extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'qt';

    protected $attributes = ['status' => 'draft'];

    protected $hidden = ['hosted_token', 'locked_terms'];

    protected function casts(): array
    {
        return [
            'discounts' => 'array',
            'subscription_data' => 'array',
            'computed' => 'array',
            'locked_terms' => 'array',
            'automatic_tax_enabled' => 'boolean',
            'metadata' => 'array',
            'days_until_due' => 'integer',
            'amount_subtotal' => 'integer',
            'amount_total' => 'integer',
            'amount_discount' => 'integer',
            'amount_tax' => 'integer',
            'from_quote_is_revision' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'finalized_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'will_expire_notified_at' => 'immutable_datetime',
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

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function fromQuote(): BelongsTo
    {
        return $this->belongsTo(self::class, 'from_quote_id');
    }

    public function lineItems(): HasMany
    {
        return $this->hasMany(QuoteLineItem::class)->orderBy('created_at')->orderBy('id');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function hasLapsed(): bool
    {
        return ($this->isDraft() || $this->isOpen()) && ! $this->expires_at->isFuture();
    }

    public function hostedUrl(): ?string
    {
        return $this->hosted_token ? url('/q/'.$this->hosted_token) : null;
    }

    public function pdfUrl(): ?string
    {
        return $this->hosted_token ? url('/q/'.$this->hosted_token.'/pdf') : null;
    }
}
