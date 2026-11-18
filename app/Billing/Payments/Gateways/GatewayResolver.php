<?php

namespace App\Billing\Payments\Gateways;

use App\Billing\Payments\PaymentManager;
use App\Billing\Payments\Providers\SandboxProvider;
use App\Billing\Support\BillingContext;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use Illuminate\Support\Collection;

/**
 * Picks where a payment is collected, inside the current account and mode. Having no gateway is a normal state:
 * customer-present entry points get payment_gateway_unavailable, renewals and dunning simply wait for merchant reports.
 */
class GatewayResolver
{
    public function __construct(private readonly GatewayRegistry $registry, private readonly PaymentManager $platform) {}

    /** @return Collection<int, PaymentGateway> active connections able to take a customer-present payment, default first */
    public function candidates(string $currency, ?int $amount = null): Collection
    {
        return PaymentGateway::query()->where('active', true)->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (PaymentGateway $g) => $g->canCollect($currency, $amount) && $g->definition()->supports(GatewayCapability::Redirect))
            ->values();
    }

    /**
     * What a customer may choose from: the account's connections, else the configured platform provider.
     *
     * @return list<GatewayTarget>
     */
    public function choices(string $currency, ?int $amount = null): array
    {
        $candidates = $this->candidates($currency, $amount);

        if ($candidates->isNotEmpty()) {
            return $candidates->map(fn (PaymentGateway $g) => $this->target($g))->all();
        }

        // Test mode mirrors live: connections that cannot take this payment are not papered over by the simulator.
        if ($this->platform->defaultFor(app(BillingContext::class)->livemode()) === SandboxProvider::KEY && PaymentGateway::query()->where('active', true)->exists()) {
            return [];
        }

        return $this->platform->configured() ? [$this->platformTarget()] : [];
    }

    public function canCollect(string $currency, ?int $amount = null): bool
    {
        return $this->choices($currency, $amount) !== [];
    }

    /** True when nothing at all can take payments in this mode (the dashboard notice). */
    public function none(): bool
    {
        return ! $this->platform->configured()
            && PaymentGateway::query()->where('active', true)->get()->every(fn (PaymentGateway $g) => $g->definition() === null);
    }

    /**
     * Customer present: an explicit connection (API `payment_gateway`), an explicit platform provider (API `provider`),
     * else the default or only candidate.
     */
    public function forPayment(string $currency, int $amount, ?string $gatewayId = null, ?string $provider = null): GatewayTarget
    {
        if ($gatewayId !== null) {
            $gateway = PaymentGateway::query()->find($gatewayId);

            if (! $gateway || ! $gateway->canCollect($currency, $amount) || ! $gateway->definition()->supports(GatewayCapability::Redirect)) {
                throw GatewayException::unavailable("The payment gateway '{$gatewayId}' is not active or cannot collect ".strtoupper($currency).' '.$amount.'.', 'payment_gateway');
            }

            return $this->target($gateway);
        }

        if ($provider !== null) {
            if (! $this->platform->configured($provider)) {
                throw GatewayException::unavailable("The payment provider '{$provider}' is not configured.", 'provider');
            }

            return $this->platformTarget($provider);
        }

        $choices = $this->choices($currency, $amount);

        if ($choices === []) {
            throw GatewayException::unavailable();
        }

        foreach ($choices as $choice) {
            if (count($choices) === 1 || $choice->gateway?->is_default) {
                return $choice;
            }
        }

        throw GatewayException::unavailable('Several payment gateways can collect this payment and none is the default; choose one with payment_gateway.', 'payment_gateway');
    }

    /** Customer absent: the connection that tokenized the method, or the platform provider for its own tokens. */
    public function offSession(Invoice $invoice, ?PaymentMethod $method): ?GatewayTarget
    {
        if ($method?->payment_gateway_id !== null) {
            $gateway = PaymentGateway::query()->find($method->payment_gateway_id);

            if (! $gateway || ! $gateway->canCollect($invoice->currency, $invoice->amount_remaining) || ! $gateway->definition()->supports(GatewayCapability::OffSession)) {
                return null;
            }

            $target = $this->target($gateway);

            return $target->driver->canChargeOffSession($method) ? $target : null;
        }

        // Test cards saved through the simulator are charged by the simulator, whatever the platform default is.
        $name = str_starts_with((string) $method?->provider_reference, SandboxProvider::TOKEN_PREFIX) ? SandboxProvider::KEY : null;

        if (! $this->platform->configured($name)) {
            return null;
        }

        $target = $this->platformTarget($name);

        return $target->driver->canChargeOffSession($method) ? $target : null;
    }

    /** The driver that started $payment, to verify its return or webhook; null when it is gone. */
    public function forStoredPayment(Payment $payment): ?GatewayTarget
    {
        if ($payment->payment_gateway_id !== null) {
            $gateway = PaymentGateway::query()->find($payment->payment_gateway_id);

            return $gateway && $this->registry->has($gateway->driver) ? $this->target($gateway) : null;
        }

        return in_array($payment->provider, $this->platform->available(), true) ? $this->platformTarget($payment->provider) : null;
    }

    public function target(PaymentGateway $gateway): GatewayTarget
    {
        $driver = $this->registry->make($gateway->connection());

        return new GatewayTarget($driver, $driver::definition(), $gateway);
    }

    public function platformTarget(?string $name = null): GatewayTarget
    {
        $driver = $this->platform->driver($name);

        return new GatewayTarget($driver, $driver::definition());
    }
}
