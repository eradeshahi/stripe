<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

#[Unguarded]
class Customer extends Model
{
    use BelongsToAccount, HasPrefixedId, SoftDeletes;

    public const ID_PREFIX = 'cus';

    protected $attributes = [
        'balance' => 0,
        'delinquent' => false,
        'tax_exempt' => 'none',
        'next_invoice_sequence' => 1,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $customer): void {
            $customer->invoice_prefix ??= strtoupper(Str::random(8));
        });
    }

    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'guest' => 'boolean',
            'delinquent' => 'boolean',
            'next_invoice_sequence' => 'integer',
            'address' => 'array',
            'shipping' => 'array',
            'preferred_locales' => 'array',
            'invoice_settings' => 'array',
            'metadata' => 'array',
        ];
    }

    public function testClock(): BelongsTo
    {
        return $this->belongsTo(TestClock::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class);
    }

    public function taxIds(): HasMany
    {
        return $this->hasMany(CustomerTaxId::class);
    }

    public function paymentMethods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class);
    }

    public function balanceTransactions(): HasMany
    {
        return $this->hasMany(CustomerBalanceTransaction::class);
    }

    public function activeEntitlements(): HasMany
    {
        return $this->hasMany(ActiveEntitlement::class);
    }

    public function creditGrants(): HasMany
    {
        return $this->hasMany(CreditGrant::class);
    }

    /** @return array{custom_fields: list<array{name: string, value: string}>|null, default_payment_method: ?string, footer: ?string, rendering_options: ?array<string, string>} */
    public function invoiceSettings(): array
    {
        return array_merge([
            'custom_fields' => null,
            'default_payment_method' => null,
            'footer' => null,
            'rendering_options' => null,
        ], $this->invoice_settings ?? []);
    }
}
