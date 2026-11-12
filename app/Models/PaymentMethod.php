<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use App\Http\Resources\PaymentMethodResource;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reference to something the merchant's payment provider holds (a card token, a bank mandate). No card
 * numbers or bank credentials ever reach this table: only the provider token and display metadata.
 */
#[Unguarded]
#[UseResource(PaymentMethodResource::class)]
class PaymentMethod extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'pm';

    public const TYPES = ['card', 'external'];

    /** Where the method came from: saved with a payment, a setup session or SetupIntent, mirrored from the gateway, the API. */
    public const ORIGINS = ['checkout', 'setup', 'gateway', 'api'];

    protected function casts(): array
    {
        return [
            'card' => 'array',
            'billing_details' => 'array',
            'metadata' => 'array',
            'detached_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class);
    }

    /** @return array{name: ?string, email: ?string, phone: ?string, address: array<string, ?string>} */
    public function billingDetails(): array
    {
        $details = $this->billing_details ?? [];
        $address = $details['address'] ?? [];

        return [
            'name' => $details['name'] ?? null,
            'email' => $details['email'] ?? null,
            'phone' => $details['phone'] ?? null,
            'address' => array_merge(array_fill_keys(['city', 'country', 'line1', 'line2', 'postal_code', 'state'], null), $address),
        ];
    }

    /** "Visa ending 4242", or "Bank x token" for non-card methods. */
    public function label(): string
    {
        return $this->type === 'card'
            ? ucfirst((string) ($this->card['brand'] ?? 'card')).' ending '.($this->card['last4'] ?? '')
            : ucfirst(str_replace(['_', '-'], ' ', $this->provider)).' token';
    }
}
