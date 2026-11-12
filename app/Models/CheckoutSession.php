<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Unguarded]
class CheckoutSession extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'cs';

    protected $attributes = ['status' => 'open', 'payment_status' => 'unpaid', 'mode' => 'subscription'];

    protected $hidden = ['secret', 'secret_hash'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'customer_details' => 'array',
            'discounts' => 'array',
            'subscription_data' => 'array',
            'metadata' => 'array',
            'allow_promotion_codes' => 'boolean',
            'automatic_tax_enabled' => 'boolean',
            'phone_number_collection' => 'boolean',
            'custom_text' => 'array',
            'shipping_allowed_countries' => 'array',
            'shipping_details' => 'array',
            'consent' => 'array',
            'amount_subtotal' => 'integer',
            'amount_total' => 'integer',
            'amount_discount' => 'integer',
            'amount_tax' => 'integer',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** @return array{0: string, 1: string} plaintext token and its lookup hash */
    public static function newSecret(): array
    {
        $token = Str::random(48);

        return [$token, hash('sha256', $token)];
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

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CheckoutSessionItem::class)->orderBy('created_at')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function hasLapsed(): bool
    {
        return $this->isOpen() && ! $this->expires_at->isFuture();
    }

    /** The hosted page; a mode=setup session's page is the gateway's. */
    public function url(): ?string
    {
        return match (true) {
            ! $this->isOpen() => null,
            $this->mode === 'setup' => $this->gateway_url,
            default => url('/c/pay/'.$this->secret),
        };
    }

    public function successRedirect(): string
    {
        return str_replace('{CHECKOUT_SESSION_ID}', $this->id, $this->success_url);
    }
}
