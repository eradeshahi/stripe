<?php

namespace App\Models;

use App\Billing\Payments\Gateways\GatewayConnection;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use App\Http\Resources\PaymentGatewayEventResource;
use App\Security\SecureUrl;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseResource;
use Illuminate\Database\Eloquent\Model;

/**
 * A merchant's connection to a gateway driver, per mode. Credentials are encrypted and write-only: the API and the
 * dashboard only ever show credentialHints(); event payloads leave them out entirely.
 */
#[Unguarded]
#[Hidden(['credentials'])]
#[UseResource(PaymentGatewayEventResource::class)]
class PaymentGateway extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'pgw';

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'active' => 'boolean',
            'is_default' => 'boolean',
            'currencies' => 'array',
            'metadata' => 'array',
            'webhook_registration' => 'array',
        ];
    }

    public function definition(): ?GatewayDefinition
    {
        return app(GatewayRegistry::class)->definition($this->driver);
    }

    public function connection(): GatewayConnection
    {
        return new GatewayConnection($this->driver, (bool) $this->livemode, (array) ($this->credentials ?? []), $this->id, $this->account_id);
    }

    /** Active, its driver still installed, and both the driver and this connection collect $currency at $amount. */
    public function canCollect(string $currency, ?int $amount = null): bool
    {
        $definition = $this->definition();
        $currency = strtolower($currency);

        return $this->active && $definition !== null && $definition->supportsCurrency($currency)
            && ($this->currencies === null || $this->currencies === [] || in_array($currency, $this->currencies, true))
            && ($amount === null || $amount >= $definition->minimum($currency));
    }

    /** @return array<string, string> secret values as "••••1234", others in full */
    public function credentialHints(): array
    {
        $definition = $this->definition();
        $hints = [];

        foreach ((array) ($this->credentials ?? []) as $name => $value) {
            $value = (string) $value;
            $secret = $definition?->field($name)?->secret ?? true;
            $hints[$name] = $secret ? '••••'.(mb_strlen($value) >= 12 ? mb_substr($value, -4) : '') : $value;
        }

        return $hints;
    }

    /** On APP_URL, never the request's Host header: this URL is registered at the gateway. */
    public function webhookUrl(): string
    {
        return SecureUrl::route('webhooks.gateways', ['gateway' => $this->id]);
    }
}
