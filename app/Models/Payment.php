<?php

namespace App\Models;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
#[Hidden(['return_token', 'redirect'])]
class Payment extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'pay';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'refunded_amount' => 'integer',
            'status' => PaymentStatus::class,
            'metadata' => 'array',
            'redirect' => 'array',
            'provider_details' => 'array',
            'reconciled_at' => 'datetime',
            'requires_refund_at' => 'datetime',
        ];
    }

    /** A gateway collected another amount than this payment and nothing refunded it (PaymentService::refuseMismatch). */
    public function isUnkeptMismatch(): bool
    {
        return $this->status === PaymentStatus::Failed && $this->failure_code === 'amount_mismatch'
            && array_key_exists('reported_amount', $this->provider_details ?? []);
    }

    /** What the gateway holds for this payment: its amount once succeeded, the reported amount of an unkept mismatch, else nothing. */
    public function collectedAmount(): int
    {
        return match (true) {
            $this->status === PaymentStatus::Succeeded => $this->amount,
            $this->isUnkeptMismatch() => (int) ($this->provider_details['reported_amount'] ?? $this->amount),
            default => 0,
        };
    }

    public function collectedCurrency(): string
    {
        $reported = $this->isUnkeptMismatch() ? ($this->provider_details['reported_currency'] ?? null) : null;

        return is_string($reported) && $reported !== '' ? strtolower($reported) : $this->currency;
    }

    /** Refunds can be recorded or issued only for money the gateway holds. */
    public function isRefundable(): bool
    {
        return $this->status === PaymentStatus::Succeeded || $this->isUnkeptMismatch();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}
