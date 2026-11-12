<?php

namespace App\Billing\Services;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\GatewayCapability;
use App\Billing\Payments\Gateways\GatewayConnection;
use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Payments\Gateways\WebhookRegistration;
use App\Billing\Support\Patch;
use App\Billing\Support\UnsafeWebhookDestination;
use App\Billing\Support\WebhookUrlGuard;
use App\Http\Rules\Metadata;
use App\Models\Payment;
use App\Models\PaymentGateway;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

/**
 * Lifecycle of merchant gateway connections. Credentials are validated against the driver's definition, stored
 * encrypted and never echoed: events and audit entries only say that they changed.
 */
class PaymentGatewayService
{
    /** A redirect the customer has not finished within this many hours no longer blocks deleting its gateway. */
    private const ABANDONED_AFTER_HOURS = 24;

    public function __construct(
        private readonly GatewayRegistry $registry,
        private readonly EventRecorder $events,
        private readonly AuditLogger $audit,
        private readonly WebhookUrlGuard $urls,
    ) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): PaymentGateway
    {
        $data = Validator::validate($this->booleans($input), [
            'driver' => ['required', 'string', Rule::in(array_keys($this->registry->classes()))],
            ...$this->rules(),
            'name' => ['nullable', 'string', 'max:100'],
        ], ['driver.in' => 'Unknown payment gateway driver. List the installed ones with GET /v1/payment_gateways/drivers.']);

        $definition = $this->registry->definition($data['driver']);
        $credentials = $this->credentials($definition, [], (array) ($data['credentials'] ?? []));

        $gateway = DB::transaction(function () use ($data, $definition, $credentials): PaymentGateway {
            $gateway = PaymentGateway::create([
                'driver' => $definition->key,
                'name' => $data['name'] ?? $definition->label,
                'credentials' => $credentials,
                'active' => (bool) ($data['active'] ?? true),
                'currencies' => $this->currencies($definition, $data['currencies'] ?? null),
                'is_default' => (bool) ($data['is_default'] ?? false),
                'metadata' => Metadata::normalize($data['metadata'] ?? null) ?: null,
            ]);

            $gateway->is_default && $this->clearOtherDefaults($gateway);
            $this->events->record('payment_gateway.created', $gateway);
            $this->audit->recordApi('payment_gateway.created', $gateway, null, ['driver' => $gateway->driver, 'name' => $gateway->name]);

            return $gateway;
        });

        // Left empty, the webhook credential is the platform's to fill: the endpoint is created at the gateway.
        $manual = array_filter(array_intersect_key($credentials, array_flip($definition->registrationFields())), 'filled');

        return $definition->supports(GatewayCapability::WebhookRegistration) && $manual === [] ? $this->registerWebhook($gateway) : $gateway;
    }

    /**
     * Creates the connection's webhook endpoint at the gateway with its own credentials and stores what it fills
     * (signing secret, webhook id). A failure is stored on the connection, never thrown: the connection still works
     * for returns, and the merchant can retry or register by hand.
     */
    public function registerWebhook(PaymentGateway $gateway): PaymentGateway
    {
        if (! $gateway->definition()?->supports(GatewayCapability::WebhookRegistration)) {
            throw GatewayException::unsupported(GatewayCapability::WebhookRegistration);
        }

        return $this->locked($gateway, fn () => $this->register($gateway, null));
    }

    /** Registration, credential changes and deletion of one connection never overlap. */
    private function locked(PaymentGateway $gateway, Closure $callback): mixed
    {
        $lock = Cache::lock("payment_gateway:webhook_registration:{$gateway->id}", 120);

        if (! $lock->get()) {
            throw BillingException::state('The webhook of this payment gateway is already being registered; try again in a minute.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function register(PaymentGateway $gateway, ?GatewayConnection $previous): PaymentGateway
    {
        $gateway = PaymentGateway::query()->findOrFail($gateway->id);
        $old = $gateway->webhook_registration['id'] ?? null;
        [$registration, $error] = $this->attemptRegistration($gateway, $old);
        // After a key change the old endpoint may live in another gateway account: it goes even if registration failed.
        $removed = $previous !== null && is_string($old) && $old !== $registration?->id;

        if ($removed) {
            $this->removeWebhookQuietly($previous, $old);
        }

        return $this->storeRegistration($gateway, $registration, $error, keepEndpoint: ! $removed);
    }

    /** @return array{0: ?WebhookRegistration, 1: ?string} the registration, or the reason it failed */
    private function attemptRegistration(PaymentGateway $gateway, ?string $old): array
    {
        $url = $gateway->webhookUrl();

        try {
            // Gateways only call public https addresses; a local or plain-http APP_URL cannot be registered.
            $this->urls->parse($url, livemode: true);
        } catch (UnsafeWebhookDestination) {
            return [null, "Automatic registration needs a public https webhook URL, and {$url} is not one (check APP_URL). Register the webhook at the gateway yourself and enter its credential."];
        }

        try {
            return [$this->registry->make($gateway->connection())->registerWebhook($url, $old), null];
        } catch (GatewayException $e) {
            return [null, $e->getMessage()];
        } catch (HttpClientException|RuntimeException $e) {
            Log::warning('Payment gateway webhook registration failed.', ['payment_gateway' => $gateway->id, 'exception' => $e::class]);

            return [null, 'The gateway could not be reached; try again later.'];
        }
    }

    private function storeRegistration(PaymentGateway $gateway, ?WebhookRegistration $registration, ?string $error, bool $keepEndpoint): PaymentGateway
    {
        return DB::transaction(function () use ($gateway, $registration, $error, $keepEndpoint): PaymentGateway {
            $gateway = PaymentGateway::query()->lockForUpdate()->findOrFail($gateway->id);
            $before = $gateway->toResource()->resolve();

            if ($registration !== null) {
                $credentials = $registration->credentials + (array) $gateway->credentials;
                ksort($credentials);
                $gateway->credentials = $credentials;
            }

            $gateway->webhook_registration = [
                'status' => $registration !== null ? 'registered' : 'failed',
                // A failed retry keeps the endpoint that may still exist, so deleting the connection still removes it.
                'id' => $registration?->id ?? ($keepEndpoint ? ($gateway->webhook_registration['id'] ?? null) : null),
                'error' => $error,
                'updated' => now()->getTimestamp(),
            ];
            $gateway->save();

            $after = $gateway->toResource()->resolve();
            $this->events->record('payment_gateway.updated', $gateway, Patch::previous($before, $after) + ($registration !== null ? ['credentials_updated' => true] : []));
            $this->auditAny($registration !== null ? 'payment_gateway.webhook_registered' : 'payment_gateway.webhook_registration_failed', $gateway, null, [
                'endpoint' => $gateway->webhook_registration['id'], 'error' => $error,
            ]);

            return $gateway;
        });
    }

    private function removeWebhookQuietly(GatewayConnection $connection, string $id): void
    {
        try {
            $this->registry->make($connection)->removeWebhook($id);
        } catch (HttpClientException|RuntimeException|InvalidArgumentException $e) {
            Log::warning('Payment gateway webhook endpoint not removed.', ['payment_gateway' => $connection->id, 'endpoint' => $id, 'exception' => $e::class]);
        }
    }

    /**
     * Credentials merge: a given key replaces the stored value, an empty value removes it. The driver cannot change.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(PaymentGateway $gateway, array $input): PaymentGateway
    {
        if (array_key_exists('driver', $input)) {
            throw BillingException::invalid('The driver of a payment gateway cannot change; create a new one.', 'driver');
        }

        $data = Validator::validate($this->booleans($input), $this->rules() + ['name' => ['sometimes', 'required', 'string', 'max:100']]);
        $definition = $gateway->definition() ?? throw BillingException::state("The driver ':driver' is no longer installed; this payment gateway can only be deleted.", replace: ['driver' => $gateway->driver]);

        $apply = fn () => $this->applyUpdate($gateway, $data, $definition, $input);

        return array_key_exists('credentials', $data) && $definition->supports(GatewayCapability::WebhookRegistration)
            ? $this->locked($gateway, $apply)
            : $apply();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $input
     */
    private function applyUpdate(PaymentGateway $gateway, array $data, GatewayDefinition $definition, array $input): PaymentGateway
    {
        $previous = $followUp = $endpoint = null;

        $gateway = DB::transaction(function () use ($gateway, $data, $definition, $input, &$previous, &$followUp, &$endpoint): PaymentGateway {
            $gateway = PaymentGateway::query()->lockForUpdate()->findOrFail($gateway->id);
            $before = $gateway->toResource()->resolve();
            $previous = $gateway->connection();
            $credentialsChanged = false;

            foreach (['name', 'active', 'is_default'] as $field) {
                if (array_key_exists($field, $data)) {
                    $gateway->{$field} = $field === 'name' ? $data[$field] : (bool) $data[$field];
                }
            }

            if (array_key_exists('currencies', $data)) {
                $gateway->currencies = $this->currencies($definition, $data['currencies']);
            }

            if (array_key_exists('metadata', $input)) {
                $gateway->metadata = Patch::metadata($gateway->metadata, $input['metadata']) ?: null;
            }

            if (array_key_exists('credentials', $data)) {
                $merged = $this->credentials($definition, (array) $gateway->credentials, (array) ($data['credentials'] ?? []));
                $credentialsChanged = $merged !== (array) $gateway->credentials;
                $followUp = $gateway->webhook_registration !== null ? $this->registrationFollowUp($definition, (array) $gateway->credentials, $merged, (array) $data['credentials']) : null;

                // The old secret belongs to the old key's endpoint: until registration succeeds, webhooks are refused.
                if ($followUp === 'register') {
                    $merged = array_diff_key($merged, array_flip($definition->registrationFields()));
                }

                $gateway->credentials = $merged;

                if ($followUp === 'manual') {
                    $endpoint = $gateway->webhook_registration['id'] ?? null;
                    $gateway->webhook_registration = null;
                }
            }

            if (! $gateway->isDirty()) {
                return $gateway;
            }

            $gateway->save();
            $gateway->is_default && $this->clearOtherDefaults($gateway);

            $after = $gateway->toResource()->resolve();
            $this->events->record('payment_gateway.updated', $gateway, Patch::previous($before, $after) + ($credentialsChanged ? ['credentials_updated' => true] : []));
            $this->auditAny('payment_gateway.updated', $gateway, null, ['changed' => array_keys(Patch::previous($before, $after)), 'credentials_updated' => $credentialsChanged]);

            return $gateway;
        });

        if ($followUp === 'register') {
            return $this->register($gateway, $previous);
        }

        if ($followUp === 'manual' && is_string($endpoint)) {
            $this->removeWebhookQuietly($previous, $endpoint);
        }

        return $gateway;
    }

    /**
     * After a credentials change of a connection whose webhook the platform registered: a webhook credential typed by
     * hand makes it manual (our endpoint is deleted), a new key registers again (it may be another gateway account).
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $typed
     */
    private function registrationFollowUp(GatewayDefinition $definition, array $old, array $new, array $typed): ?string
    {
        $fields = array_flip($definition->registrationFields());

        if (array_intersect_key($typed, $fields) !== [] && array_intersect_key($old, $fields) != array_intersect_key($new, $fields)) {
            return 'manual';
        }

        return array_diff_key($old, $fields) != array_diff_key($new, $fields) ? 'register' : null;
    }

    /**
     * Refused while a payment of this gateway is still in flight; abandoned redirects are canceled with it. Deleting
     * the default makes the only other active connection of this mode the default (none when several remain).
     */
    public function delete(PaymentGateway $gateway): void
    {
        $gateway->definition()?->supports(GatewayCapability::WebhookRegistration)
            ? $this->locked($gateway, fn () => $this->destroy($gateway))
            : $this->destroy($gateway);
    }

    private function destroy(PaymentGateway $gateway): void
    {
        $endpoint = null;

        DB::transaction(function () use (&$gateway, &$endpoint): void {
            $gateway = PaymentGateway::query()->lockForUpdate()->findOrFail($gateway->id);
            $endpoint = $gateway->definition() !== null ? ($gateway->webhook_registration['id'] ?? null) : null;

            if ($this->inFlight($gateway)->exists()) {
                throw BillingException::state('This payment gateway still has payments in progress. Deactivate it instead, and delete it once they are settled.');
            }

            Payment::query()->where('payment_gateway_id', $gateway->id)->where('status', PaymentStatus::RequiresAction)
                ->update(['status' => PaymentStatus::Canceled]);

            $this->events->record('payment_gateway.deleted', $gateway, extra: ['deleted' => true]);
            $this->auditAny('payment_gateway.deleted', $gateway, ['driver' => $gateway->driver, 'name' => $gateway->name]);
            $gateway->delete();

            $gateway->is_default && $this->promoteSuccessor($gateway);
        });

        // The endpoint the platform created would keep calling a URL that now answers 404.
        is_string($endpoint) && $this->removeWebhookQuietly($gateway->connection(), $endpoint);
    }

    private function promoteSuccessor(PaymentGateway $deleted): void
    {
        $remaining = PaymentGateway::query()->where('active', true)->lockForUpdate()->get()->filter(fn (PaymentGateway $g) => $g->definition() !== null);

        if ($remaining->count() !== 1) {
            return;
        }

        $successor = $remaining->first();
        $successor->update(['is_default' => true]);
        $this->events->record('payment_gateway.updated', $successor, ['is_default' => false]);
        $this->auditAny('payment_gateway.updated', $successor, null, ['changed' => ['is_default'], 'credentials_updated' => false, 'replaces' => $deleted->id]);
    }

    /** @return Builder<Payment> */
    private function inFlight(PaymentGateway $gateway): Builder
    {
        return Payment::query()->where('payment_gateway_id', $gateway->id)->where(fn ($q) => $q
            ->where('status', PaymentStatus::Pending)
            ->orWhere(fn ($q) => $q->where('status', PaymentStatus::RequiresAction)->where('created_at', '>', now()->subHours(self::ABANDONED_AFTER_HOURS))));
    }

    /**
     * Form-encoded "true"/"false" as booleans.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function booleans(array $input): array
    {
        foreach (['active', 'is_default'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $input[$key];
            }
        }

        return $input;
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:4096'],
            'active' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
            'currencies' => ['nullable', 'array', 'max:50'],
            'currencies.*' => ['string', 'alpha', 'size:3'],
            'metadata' => ['nullable', new Metadata],
        ];
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $changes
     * @return array<string, string>
     */
    private function credentials(GatewayDefinition $definition, array $current, array $changes): array
    {
        foreach ($changes as $name => $value) {
            if ($definition->field((string) $name) === null) {
                throw BillingException::invalid("Unknown credential ':name' for the :key driver.", "credentials[{$name}]", replace: ['name' => $name, 'key' => $definition->key]);
            }

            if ($value === null || $value === '') {
                unset($current[$name]);
            } else {
                $current[$name] = (string) $value;
            }
        }

        foreach ($definition->credentials as $field) {
            if ($field->required && blank($current[$field->name] ?? null)) {
                throw BillingException::invalid("The credential ':name' (:label) is required.", "credentials[{$field->name}]", replace: ['name' => $field->name, 'label' => $field->label]);
            }
        }

        ksort($current);

        return $current;
    }

    /**
     * @param  list<string>|null  $currencies
     * @return list<string>|null
     */
    private function currencies(GatewayDefinition $definition, ?array $currencies): ?array
    {
        if ($currencies === null || $currencies === []) {
            return null;
        }

        $currencies = array_values(array_unique(array_map('strtolower', $currencies)));

        foreach ($currencies as $currency) {
            if (! $definition->supportsCurrency($currency)) {
                throw BillingException::invalid('The :key driver cannot collect :currency.', 'currencies', replace: ['key' => $definition->key, 'currency' => strtoupper($currency)]);
            }
        }

        return $currencies;
    }

    /** Whoever acts (API key or signed-in user) is the one recorded; the other logger call is a no-op. */
    private function auditAny(string $action, PaymentGateway $gateway, ?array $before = null, ?array $after = null): void
    {
        $this->audit->recordApi($action, $gateway, $before, $after);
        $this->audit->record($action, $gateway, $before, $after);
    }

    /** One default at a time: the connections that lose the flag get their own event and audit entry. */
    private function clearOtherDefaults(PaymentGateway $gateway): void
    {
        PaymentGateway::query()->whereKeyNot($gateway->id)->where('is_default', true)->get()->each(function (PaymentGateway $other) use ($gateway): void {
            $other->update(['is_default' => false]);
            $this->events->record('payment_gateway.updated', $other, ['is_default' => true]);
            $this->auditAny('payment_gateway.updated', $other, null, ['changed' => ['is_default'], 'credentials_updated' => false, 'replaced_by' => $gateway->id]);
        });
    }
}
