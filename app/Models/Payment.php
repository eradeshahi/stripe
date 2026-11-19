<?php

namespace App\Models;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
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

    /** The bank confirmed the money and then refused the reversal the driver asked for: it is still at the bank (PaymentService::holdUnreversed). */
    public function isHeldUnreversed(): bool
    {
        return $this->status === PaymentStatus::Failed && str_ends_with((string) $this->failure_code, '_not_reversed');
    }

    /** What the gateway holds for this payment: its amount once succeeded or held unreversed, the reported amount of an unkept mismatch, else nothing. */
    public function collectedAmount(): int
    {
        return match (true) {
            $this->status === PaymentStatus::Succeeded, $this->isHeldUnreversed() => $this->amount,
            $this->isUnkeptMismatch() => (int) ($this->provider_details['reported_amount'] ?? $this->amount),
            default => 0,
        };
    }

    public function collectedCurrency(): string
    {
        $reported = $this->isUnkeptMismatch() ? ($this->provider_details['reported_currency'] ?? null) : null;

        return is_string($reported) && $reported !== '' ? strtolower($reported) : $this->currency;
    }

    /** What the gateway collected beyond the merchant's report of this payment under its reference (PaymentService::flagOverCollection). */
    public function overCollectedAmount(): int
    {
        return $this->status === PaymentStatus::Succeeded ? (int) ($this->provider_details['over_collected_amount'] ?? 0) : 0;
    }

    /** What refunds must reach before requires_refund_at clears: the over-collected part of kept money, else all the gateway holds. */
    public function refundDue(): int
    {
        return $this->overCollectedAmount() ?: $this->collectedAmount();
    }

    /** Refunds can be recorded or issued only for money the gateway holds. */
    public function isRefundable(): bool
    {
        return $this->status === PaymentStatus::Succeeded || $this->isUnkeptMismatch() || $this->isHeldUnreversed();
    }

    /**
     * Money the invoice payment ledger counts: a row of this payment, or the merchant's report of its provider reference
     * on its invoice (recordPayment treats that reference as the same money and records nothing twice).
     */
    public function scopeInLedger(Builder $query): void
    {
        $query->whereExists(fn ($ledger) => $ledger->selectRaw('1')->from('invoice_payments')
            ->where(fn ($q) => $q->whereColumn('invoice_payments.payment_id', 'payments.id')
                ->orWhere(fn ($q) => $q->whereColumn('invoice_payments.invoice_id', 'payments.invoice_id')
                    ->whereRaw('invoice_payments.reference = coalesce(payments.provider_reference, payments.id)'))));
    }

    public function reachedLedger(): bool
    {
        return static::query()->whereKey($this->id)->inLedger()->exists();
    }

    /** Its connection reports refunds made at the gateway (Stripe, PayPal), so their status is the gateway's alone. */
    public function gatewayReportsRefunds(): bool
    {
        return $this->payment_gateway_id !== null
            && (app(GatewayRegistry::class)->definition($this->provider)?->supports(GatewayCapability::RefundWebhooks) ?? false);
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
