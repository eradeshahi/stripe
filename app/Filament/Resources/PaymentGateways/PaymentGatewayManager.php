<?php

namespace App\Filament\Resources\PaymentGateways;

use App\Billing\Services\AuditLogger;
use App\Billing\Services\PaymentGatewayService;
use App\Billing\Support\BillingContext;
use App\Models\PaymentGateway;
use App\Security\PasswordConfirmation;
use Illuminate\Support\Facades\Gate;

/** Dashboard entry point for gateway connections: owner/admin only, a fresh password for anything touching credentials. */
class PaymentGatewayManager
{
    public function __construct(
        private PaymentGatewayService $gateways,
        private AuditLogger $audit,
        private BillingContext $context,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data): PaymentGateway
    {
        $this->authorize(sensitive: true);

        $gateway = $this->gateways->create($data);
        $this->audit->record('payment_gateway.connected', $gateway, after: ['driver' => $gateway->driver, 'name' => $gateway->name]);

        return $gateway;
    }

    /** @param  array<string, mixed>  $data  name, active, is_default, currencies (no credentials) */
    public function update(PaymentGateway $gateway, array $data): PaymentGateway
    {
        $this->authorize();
        unset($data['credentials']);

        return $this->gateways->update($gateway, $data);
    }

    /**
     * @param  array<string, string>  $credentials  only the values the user typed; the rest are kept
     * @param  list<string>  $remove  optional credentials to delete (the service refuses required ones)
     */
    public function updateCredentials(PaymentGateway $gateway, array $credentials, array $remove = []): PaymentGateway
    {
        $this->authorize(sensitive: true);

        $typed = array_filter($credentials, 'filled');
        $removed = array_values(array_diff($remove, array_keys($typed)));
        // One audit row, the specific one: no generic payment_gateway.updated next to it.
        $updated = $this->audit->muted(fn () => $this->gateways->update($gateway, ['credentials' => $typed + array_fill_keys($removed, '')]));
        $this->audit->record('payment_gateway.credentials_updated', $gateway, after: ['fields' => array_keys($typed), 'removed' => $removed]);

        return $updated;
    }

    public function registerWebhook(PaymentGateway $gateway): PaymentGateway
    {
        $this->authorize(sensitive: true);

        return $this->gateways->registerWebhook($gateway);
    }

    public function delete(PaymentGateway $gateway): void
    {
        $this->authorize();
        $this->gateways->delete($gateway);
    }

    private function authorize(bool $sensitive = false): void
    {
        Gate::authorize('settings.write');
        abort_unless($this->context->active(), 403);

        if ($sensitive) {
            app(PasswordConfirmation::class)->ensureRecent();
        }
    }
}
