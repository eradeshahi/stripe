<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Enums\InvoiceStatus;
use App\Support\Traits\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Factories.HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Invoice extends Model
{
    use HasFactory;
    use HasUuidPrimaryKey;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'subscription_id',
        'invoice_code',
        'status',
        'amount_due_cents',
        'amount_paid_cents',
        'subtotal_cents',
        'discount_total_cents',
        'currency_code',
        'billing_period_start',
        'billing_period_end',
        'due_at',
        'paid_at',
        'external_payment_reference',
        'metadata',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'status' => InvoiceStatus::class,
        'amount_due_cents' => 'int',
        'amount_paid_cents' => 'int',
        'subtotal_cents' => 'int',
        'discount_total_cents' => 'int',
        'billing_period_start' => 'immutable_datetime',
        'billing_period_end' => 'immutable_datetime',
        'due_at' => 'immutable_datetime',
        'paid_at' => 'immutable_datetime',
        'metadata' => 'array',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function lineItems(): HasMany
    {
        return $this->hasMany(InvoiceLineItem::class);
    }

    public function webhookRequests(): HasMany
    {
        return $this->hasMany(WebhookRequest::class);
    }
}

