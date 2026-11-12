<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\GatewayCustomers;
use App\Billing\Payments\Gateways\PaymentMethodNotice;
use App\Billing\Support\Countries;
use App\Billing\Support\Patch;
use App\Http\Rules\CountryCode;
use App\Http\Rules\Metadata;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Payment methods are references to provider tokens. Attaching one to a customer is what makes it usable as
 * `invoice_settings.default_payment_method` or a subscription's `default_payment_method`; detaching is final.
 */
class PaymentMethodService
{
    public const MAX_PER_CUSTOMER = 50;

    private const CARD_FIELDS = ['brand', 'last4', 'exp_month', 'exp_year'];

    private const ADDRESS_FIELDS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    private const ENDED = [SubscriptionStatus::Canceled, SubscriptionStatus::IncompleteExpired];

    public function __construct(private readonly EventRecorder $events, private readonly GatewayCustomers $gatewayCustomers) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'type' => ['required', 'in:'.implode(',', PaymentMethod::TYPES)],
            'provider' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9_.-]{0,39}$/'],
            'payment_gateway' => ['nullable', 'string', 'max:40'],
            'provider_reference' => ['required', 'string', 'max:191'],
            'card' => ['nullable', 'array:'.implode(',', self::CARD_FIELDS)],
            'card.brand' => ['required_with:card', 'string', 'max:20', 'regex:/^[A-Za-z0-9_ -]+$/'],
            'card.last4' => ['required_with:card', 'string', 'regex:/^\d{4}$/'],
            'card.exp_month' => ['required_with:card', 'integer', 'between:1,12'],
            'card.exp_year' => ['required_with:card', 'integer', 'between:2000,2200'],
            ...self::detailRules(),
        ];
    }

    /** @return array<string, mixed> */
    public static function detailRules(): array
    {
        return [
            'billing_details' => ['nullable', 'array:name,email,phone,address'],
            'billing_details.name' => ['nullable', 'string', 'max:256'],
            'billing_details.email' => ['nullable', 'string', 'max:512', 'regex:/^[^@\s]+@[^@\s]+$/'],
            'billing_details.phone' => ['nullable', 'string', 'max:20'],
            'billing_details.address' => ['nullable', 'array:'.implode(',', self::ADDRESS_FIELDS)],
            'billing_details.address.city' => ['nullable', 'string', 'max:100'],
            'billing_details.address.country' => ['nullable', 'string', new CountryCode],
            'billing_details.address.line1' => ['nullable', 'string', 'max:200'],
            'billing_details.address.line2' => ['nullable', 'string', 'max:200'],
            'billing_details.address.postal_code' => ['nullable', 'string', 'max:30'],
            'billing_details.address.state' => ['nullable', 'string', 'max:100'],
            'metadata' => ['nullable', new Metadata],
        ];
    }

    /** @param  array<string, mixed>  $data  validated with rules() */
    public function create(array $data): PaymentMethod
    {
        $type = $data['type'];
        $card = $data['card'] ?? null;

        if ($type === 'card' && ! $card) {
            throw BillingException::invalid('card is required when type is card.', 'card');
        }

        if ($type !== 'card' && $card) {
            throw BillingException::invalid('card can only be set when type is card.', 'card');
        }

        if ($type === 'external' && blank($data['provider'] ?? null)) {
            throw BillingException::invalid('provider is required when type is external.', 'provider');
        }

        $gateway = null;

        if (filled($data['payment_gateway'] ?? null)) {
            $gateway = PaymentGateway::query()->find($data['payment_gateway']) ?? throw BillingException::noSuch("No such payment gateway: ':id'", 'payment_gateway', replace: ['id' => $data['payment_gateway']]);
        }

        try {
            // Own (sub)transaction: on Postgres a unique violation poisons the surrounding transaction, if any.
            return DB::transaction(fn () => PaymentMethod::create([
                'type' => $type,
                'provider' => $gateway?->driver ?? $data['provider'] ?? config('billing.payments.default'),
                'payment_gateway_id' => $gateway?->id ?? $data['payment_gateway_id'] ?? null,
                'provider_reference' => $data['provider_reference'],
                'origin' => in_array($data['origin'] ?? null, PaymentMethod::ORIGINS, true) ? $data['origin'] : 'api',
                'card' => $card ? ['brand' => strtolower($card['brand']), 'last4' => (string) $card['last4'], 'exp_month' => (int) $card['exp_month'], 'exp_year' => (int) $card['exp_year']] : null,
                'billing_details' => $this->details([], $data['billing_details'] ?? []) ?: null,
                'metadata' => Metadata::normalize($data['metadata'] ?? null) ?: null,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new BillingException('A payment method with this provider and provider_reference already exists.', param: 'provider_reference', errorCode: 'resource_already_exists');
        }
    }

    /** @param  array<string, mixed>  $data  billing_details, metadata, card{exp_month, exp_year} */
    public function update(PaymentMethod $method, array $data): PaymentMethod
    {
        if (! empty($data['card']) && $method->type !== 'card') {
            throw BillingException::invalid('card can only be updated on a card payment method.', 'card');
        }

        return DB::transaction(function () use ($method, $data): PaymentMethod {
            $method = PaymentMethod::query()->lockForUpdate()->findOrFail($method->id);
            $before = $method->toResource()->resolve();

            if (array_key_exists('billing_details', $data)) {
                $method->billing_details = $this->details($method->billing_details ?? [], $data['billing_details'] ?? []) ?: null;
            }

            if (array_key_exists('metadata', $data)) {
                $method->metadata = Patch::metadata($method->metadata, $data['metadata']) ?: null;
            }

            foreach (['exp_month', 'exp_year'] as $field) {
                if (isset($data['card'][$field])) {
                    $method->card = array_merge($method->card, [$field => (int) $data['card'][$field]]);
                }
            }

            if ($method->isDirty()) {
                $method->save();
                $this->events->record('payment_method.updated', $method, Patch::previous($before, $method->toResource()->resolve()));
            }

            return $method;
        });
    }

    public function attach(PaymentMethod $method, Customer $customer): PaymentMethod
    {
        return DB::transaction(function () use ($method, $customer): PaymentMethod {
            $method = PaymentMethod::query()->lockForUpdate()->findOrFail($method->id);

            if ($method->detached_at) {
                throw BillingException::invalid('A payment method that was detached cannot be attached again; create a new one.', 'payment_method');
            }

            // Attaching again to the same customer is a no-op, as in Stripe.
            if ($method->customer_id === $customer->id) {
                return $method;
            }

            if ($method->customer_id) {
                throw BillingException::invalid('This payment method is already attached to a customer.', 'payment_method');
            }

            // The customer row serializes concurrent attaches, so the cap holds.
            Customer::query()->lockForUpdate()->find($customer->id);

            if (PaymentMethod::query()->where('customer_id', $customer->id)->count() >= self::MAX_PER_CUSTOMER) {
                throw BillingException::invalid('A customer can have at most :max payment methods.', 'customer', replace: ['max' => self::MAX_PER_CUSTOMER]);
            }

            $method->update(['customer_id' => $customer->id]);
            $this->events->record('payment_method.attached', $method);

            return $method;
        });
    }

    /** Detaching is final and clears every default that pointed at the method. */
    public function detach(PaymentMethod $method): PaymentMethod
    {
        return DB::transaction(function () use ($method): PaymentMethod {
            $method = PaymentMethod::query()->lockForUpdate()->findOrFail($method->id);
            $customerId = $method->customer_id ?? throw BillingException::invalid('This payment method is not attached to a customer.', 'payment_method');

            $this->clearDefaults($method, $customerId);
            $method->update(['customer_id' => null, 'detached_at' => now()]);
            $this->events->record('payment_method.detached', $method, ['customer' => $customerId]);

            return $method;
        });
    }

    public function detachAll(Customer $customer): void
    {
        PaymentMethod::query()->where('customer_id', $customer->id)->get()->each(fn (PaymentMethod $method) => $this->detach($method));
    }

    /** Customer default; with $propagate also the subscriptions that carry a default of their own (portal, dashboard). */
    public function setDefault(Customer $customer, PaymentMethod $method, bool $propagate = false): void
    {
        DB::transaction(function () use ($customer, $method, $propagate): void {
            // Locked so a concurrent detach cannot leave a default pointing at a detached method.
            if (PaymentMethod::query()->lockForUpdate()->find($method->id)?->customer_id !== $customer->id) {
                throw BillingException::invalid('The payment method is not attached to this customer.', 'payment_method');
            }

            $this->setCustomerDefault($customer, $method->id);

            if ($propagate) {
                $this->liveSubscriptions($customer->id)->whereNotNull('default_payment_method')->where('default_payment_method', '!=', $method->id)->get()
                    ->each(fn (Subscription $subscription) => $this->setSubscriptionDefault($subscription, $method->id));
            }
        });
    }

    /** A default must be a payment method attached to that very customer. */
    public function assertAttached(?string $id, string $customerId, string $param): void
    {
        if ($id === null || PaymentMethod::query()->whereKey($id)->where('customer_id', $customerId)->exists()) {
            return;
        }

        throw new BillingException('The customer does not have a payment method with the ID :id. The payment method must be attached to the customer.', param: $param, errorCode: 'resource_missing', replace: ['id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $data  schedule input: default_settings and phases
     * @param  list<string>  $stored  ids the schedule already carries: echoing them back on update does not fail
     */
    public function assertScheduleDefaults(string $customerId, array $data, array $stored = []): void
    {
        $check = fn (?string $id, string $param) => in_array($id, $stored, true) || $this->assertAttached($id, $customerId, $param);

        $check($data['default_settings']['default_payment_method'] ?? null, 'default_settings[default_payment_method]');

        foreach (array_values($data['phases'] ?? []) as $index => $phase) {
            $check($phase['default_payment_method'] ?? null, "phases[{$index}][default_payment_method]");
        }
    }

    public function forSubscription(Subscription $subscription): ?PaymentMethod
    {
        return $this->attached($subscription->customer_id, $subscription->default_payment_method)
            ?? $this->attached($subscription->customer_id, $this->customerDefault($subscription->customer_id));
    }

    /** The method an off-session charge of the invoice uses: the subscription's default, else the customer's. */
    public function forInvoice(Invoice $invoice): ?PaymentMethod
    {
        $subscription = $invoice->subscription_id ? Subscription::query()->find($invoice->subscription_id) : null;

        return $subscription
            ? $this->forSubscription($subscription)
            : $this->attached($invoice->customer_id, $this->customerDefault($invoice->customer_id));
    }

    /**
     * Provider callback that returns a reusable token: store it on the paying customer and make it their default
     * when nothing else is. A bad or conflicting token never fails the payment it came with.
     *
     * @param  array<string, mixed>  $details  type, token, card{brand,last4,exp_month,exp_year}, billing_details
     */
    public function attachFromCallback(Payment $payment, array $details, string $provider): ?PaymentMethod
    {
        $data = $this->callbackData($details, $provider, $payment->payment_gateway_id) + ['origin' => 'checkout'];

        $customer = Customer::query()->find($payment->customer_id);

        if (! $customer || Validator::make($data, self::rules())->fails()) {
            return null;
        }

        try {
            // Savepoint: a failed create or attach (cap, unique race) rolls back alone, never the payment.
            $method = DB::transaction(function () use ($data, $provider, $customer): ?PaymentMethod {
                $method = PaymentMethod::query()->where('provider', $provider)->where('provider_reference', $data['provider_reference'])->first();

                if ($method && $method->customer_id !== $customer->id && ($method->customer_id || $method->detached_at)) {
                    return null;
                }

                $method ??= $this->create($data);
                $this->promote($method, 'checkout');

                return $method->customer_id === $customer->id ? $method : $this->attach($method, $customer);
            });
        } catch (BillingException) {
            return null;
        }

        if (! $method) {
            return null;
        }

        $payment->update(['payment_method_id' => $method->id]);

        if ($this->customerDefault($customer->id) === null) {
            $this->setCustomerDefault($customer, $method->id);
        }

        $subscriptionId = Invoice::query()->whereKey($payment->invoice_id)->value('subscription_id');
        $subscription = $subscriptionId ? Subscription::query()->find($subscriptionId) : null;

        if ($subscription && $subscription->default_payment_method === null && ! in_array($subscription->status, self::ENDED, true)) {
            $this->setSubscriptionDefault($subscription, $method->id);
        }

        return $method;
    }

    /**
     * A method the gateway reports for one of its customers (a signed webhook, re-fetched from the gateway) or that a
     * setup session saved: attached to our customer, refreshed, or detached. The customer comes from the setup
     * session, the stored mapping or the gateway customer's own reference to us, and these must agree; an unknown
     * customer is ignored. A token never moves between customers and a detached method stays detached. Becomes the
     * customer's default only when they have none. Runs inside the caller's transaction.
     */
    public function mirror(PaymentGateway $gateway, PaymentMethodNotice $notice): ?PaymentMethod
    {
        if ($notice->action === PaymentMethodNotice::CUSTOMER_DELETED) {
            $this->gatewayCustomers->forget($gateway->id, $notice->token);

            return null;
        }

        $method = PaymentMethod::query()->where('provider', $gateway->driver)->where('provider_reference', $notice->token)->first();

        if ($method && $method->payment_gateway_id !== null && $method->payment_gateway_id !== $gateway->id) {
            return null;
        }

        if ($notice->action === PaymentMethodNotice::DETACHED) {
            try {
                return $method?->customer_id && $method->payment_gateway_id === $gateway->id ? $this->detach($method) : null;
            } catch (BillingException) {
                return null; // detached meanwhile by a concurrent delivery
            }
        }

        $session = $this->setupSession($gateway, $notice);
        $customer = $this->mirroredCustomer($gateway, $notice, $session);
        $data = ['provider_reference' => $notice->token] + $this->callbackData($notice->details ?? [], $gateway->driver, $gateway->id) + ['origin' => $notice->origin];

        if (! $customer || Validator::make($data, self::rules())->fails()
            || ($method && ($method->detached_at || ($method->customer_id && $method->customer_id !== $customer->id)))) {
            return null;
        }

        try {
            // Savepoint: a concurrent delivery creating the same token, or the 50-method cap, leaves nothing behind.
            $method = DB::transaction(function () use ($method, $data, $customer): PaymentMethod {
                $method = $method ? $this->sync($method, $data) : $this->create($data);

                return $method->customer_id === $customer->id ? $method : $this->attach($method, $customer);
            });
        } catch (BillingException) {
            return null;
        }

        if ($this->customerDefault($customer->id) === null) {
            $this->setCustomerDefault($customer, $method->id);
        }

        if ($session?->isOpen()) {
            $session->update(['status' => 'complete', 'payment_method_id' => $method->id, 'completed_at' => now()]);
            $this->events->record('checkout.session.completed', $session);
        }

        return $method;
    }

    /**
     * The gateway's view of its own token wins: card and billing details are replaced, an event only on a change.
     *
     * @param  array<string, mixed>  $data
     */
    private function sync(PaymentMethod $method, array $data): PaymentMethod
    {
        $method = PaymentMethod::query()->lockForUpdate()->findOrFail($method->id);
        $before = $method->toResource()->resolve();

        if ($method->type === 'card' && is_array($data['card'] ?? null)) {
            $card = $data['card'];
            $method->card = ['brand' => strtolower($card['brand']), 'last4' => (string) $card['last4'], 'exp_month' => (int) $card['exp_month'], 'exp_year' => (int) $card['exp_year']];
        }

        if (! empty($data['billing_details'])) {
            $method->billing_details = $this->details([], $data['billing_details']) ?: null;
        }

        $method->payment_gateway_id ??= $data['payment_gateway_id'];
        $this->promote($method, $data['origin'], save: false);

        if ($method->isDirty()) {
            $method->save();
            $this->events->record('payment_method.updated', $method, Patch::previous($before, $method->toResource()->resolve()));
        }

        return $method;
    }

    /** A method first seen through the gateway's own event is credited to the flow that saved it once that is known. */
    private function promote(PaymentMethod $method, string $origin, bool $save = true): void
    {
        if (in_array($method->origin, [null, 'gateway'], true) && in_array($origin, ['checkout', 'setup'], true)) {
            $method->origin = $origin;
            $save && $method->save();
        }
    }

    private function setupSession(PaymentGateway $gateway, PaymentMethodNotice $notice): ?CheckoutSession
    {
        $session = $notice->setupSession === null ? null
            : CheckoutSession::query()->where('mode', 'setup')->where('payment_gateway_id', $gateway->id)->lockForUpdate()->find($notice->setupSession);

        return $session && $session->provider_reference !== null && $session->provider_reference === ($notice->sessionReference ?? $session->provider_reference) ? $session : null;
    }

    /** The setup session's customer, the mapping and the gateway customer's own reference to us must name one customer. */
    private function mirroredCustomer(PaymentGateway $gateway, PaymentMethodNotice $notice, ?CheckoutSession $session): ?Customer
    {
        $mapped = $notice->customerReference !== null ? $this->gatewayCustomers->customerId($gateway->id, $notice->customerReference) : null;
        $candidates = array_values(array_unique(array_filter([$session?->customer_id, $mapped, $notice->customerHint])));
        $customer = count($candidates) === 1 ? Customer::query()->find($candidates[0]) : null;

        if ($customer && $mapped === null && $notice->customerReference !== null && ! $this->gatewayCustomers->remember($gateway->id, $customer->id, $notice->customerReference)) {
            return null;
        }

        return $customer;
    }

    /**
     * Gateway details reduced to the documented fields; unknown keys and countries are dropped, not refused.
     *
     * @param  array<string, mixed>  $details  type, token, card{brand,last4,exp_month,exp_year}, billing_details
     * @return array<string, mixed>
     */
    private function callbackData(array $details, string $provider, ?string $gatewayId): array
    {
        $data = [
            'type' => $details['type'] ?? (isset($details['card']) ? 'card' : 'external'),
            'provider' => $provider,
            'payment_gateway_id' => $gatewayId,
            'provider_reference' => $details['token'] ?? null,
            'card' => is_array($details['card'] ?? null) ? Arr::only($details['card'], self::CARD_FIELDS) : null,
            'billing_details' => is_array($details['billing_details'] ?? null) ? Arr::only($details['billing_details'], ['name', 'email', 'phone', 'address']) : null,
        ];

        if (is_array($data['billing_details']['address'] ?? null)) {
            $data['billing_details']['address'] = Arr::only($data['billing_details']['address'], self::ADDRESS_FIELDS);

            // A country the gateway sends that the list does not know (Stripe's XK) is dropped, not the whole method.
            $country = $data['billing_details']['address']['country'] ?? null;

            if ($country !== null && ! (is_string($country) && Countries::valid($country))) {
                unset($data['billing_details']['address']['country']);
            }
        }

        return $data;
    }

    /**
     * Nested keys merge, null removes a key.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function details(array $current, array $changes): array
    {
        foreach ($changes as $key => $value) {
            $current[$key] = $key === 'address' && is_array($value) ? array_merge($current['address'] ?? [], Countries::normalizeAddress($value)) : $value;
        }

        $current['address'] = array_filter($current['address'] ?? [], fn ($v) => $v !== null && $v !== '');

        return array_filter($current, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    private function attached(string $customerId, ?string $id): ?PaymentMethod
    {
        return $id === null ? null : PaymentMethod::query()->whereKey($id)->where('customer_id', $customerId)->first();
    }

    private function customerDefault(string $customerId): ?string
    {
        return Customer::withTrashed()->find($customerId)?->invoiceSettings()['default_payment_method'];
    }

    private function setCustomerDefault(Customer $customer, ?string $id): void
    {
        $customer = Customer::query()->lockForUpdate()->find($customer->id);

        if (! $customer || $customer->invoiceSettings()['default_payment_method'] === $id) {
            return;
        }

        $before = $customer->invoiceSettings();
        $customer->update(['invoice_settings' => array_merge($before, ['default_payment_method' => $id])]);
        $this->events->record('customer.updated', $customer, ['invoice_settings' => $before]);
    }

    private function setSubscriptionDefault(Subscription $subscription, ?string $id): void
    {
        $previous = $subscription->default_payment_method;
        $subscription->update(['default_payment_method' => $id]);
        $this->events->record('customer.subscription.updated', $subscription, ['default_payment_method' => $previous]);
    }

    private function clearDefaults(PaymentMethod $method, string $customerId): void
    {
        $customer = Customer::query()->find($customerId);

        if ($customer?->invoiceSettings()['default_payment_method'] === $method->id) {
            $this->setCustomerDefault($customer, null);
        }

        $this->liveSubscriptions($customerId)->where('default_payment_method', $method->id)->get()
            ->each(fn (Subscription $subscription) => $this->setSubscriptionDefault($subscription, null));
    }

    /** @return Builder<Subscription> */
    private function liveSubscriptions(string $customerId): Builder
    {
        return Subscription::query()->where('customer_id', $customerId)->whereNotIn('status', array_map(fn (SubscriptionStatus $s) => $s->value, self::ENDED));
    }
}
