<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Countries;
use App\Http\Rules\Metadata;
use App\Models\Customer;
use App\Models\SubscriptionSchedule;
use Illuminate\Support\Facades\DB;

class CustomerService
{
    private const NESTED = ['invoice_settings', 'address', 'shipping'];

    public function __construct(
        private readonly EventRecorder $events,
        private readonly CustomerBalanceService $balances,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly BillingContext $context,
        private readonly PaymentMethodService $paymentMethods,
    ) {}

    /** @param  array<string, mixed>  $data  validated request data */
    public function create(array $data): Customer
    {
        $balance = (int) ($data['balance'] ?? 0);
        $currency = isset($data['currency']) ? strtolower($data['currency']) : null;
        // Guest customers (one-time checkout without customer creation) stay out of the API list and raise no event.
        $guest = (bool) ($data['guest'] ?? false);
        unset($data['balance'], $data['currency'], $data['guest']);

        // A new customer has no payment methods yet, so a default cannot be set on create.
        $this->assertDefaultMethod($data, null, new Customer);

        return DB::transaction(function () use ($data, $balance, $currency, $guest): Customer {
            $customer = Customer::create($this->attributes($data, new Customer) + ['currency' => $currency, 'guest' => $guest]);

            if ($balance !== 0) {
                $this->balances->apply($customer, $balance, 'initial', $currency ?? $this->defaultCurrency(), ['silent' => true]);
            }

            $guest || $this->events->record('customer.created', $customer);

            return $customer;
        });
    }

    /** @param  array<string, mixed>  $data  validated request data */
    public function update(Customer $customer, array $data): Customer
    {
        if (isset($data['currency'])) {
            $data['currency'] = strtolower($data['currency']);
        }

        $this->assertDefaultMethod($data, $customer->invoiceSettings()['default_payment_method'], $customer);

        return DB::transaction(function () use ($customer, $data): Customer {
            $customer->fill($this->attributes($data, $customer));

            if ($customer->isDirty()) {
                $previous = collect($customer->getDirty())->map(fn ($_, $key) => $customer->getOriginal($key))->all();

                $customer->save();
                $this->events->record('customer.updated', $customer, $previous);
            }

            return $customer;
        });
    }

    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer): void {
            $customer->subscriptions()
                ->whereNotIn('status', array_map(fn (SubscriptionStatus $s) => $s->value, [SubscriptionStatus::Canceled, SubscriptionStatus::IncompleteExpired]))
                ->get()
                ->each(fn ($subscription) => $this->lifecycle->end($subscription, now()->toImmutable()));

            SubscriptionSchedule::query()->where('customer_id', $customer->id)
                ->whereIn('status', [SubscriptionSchedule::NOT_STARTED, SubscriptionSchedule::ACTIVE])->get()
                ->each(function (SubscriptionSchedule $schedule): void {
                    $previous = ['status' => $schedule->status];
                    $schedule->update(['status' => SubscriptionSchedule::CANCELED, 'canceled_at' => now()]);
                    $this->events->record('subscription_schedule.canceled', $schedule, $previous);
                });

            $this->paymentMethods->detachAll($customer);
            $customer->delete();
            $this->events->record('customer.deleted', $customer);
        });
    }

    /** @param  array<string, mixed>  $data */
    private function assertDefaultMethod(array $data, ?string $current, Customer $customer): void
    {
        $id = $data['invoice_settings']['default_payment_method'] ?? null;

        if ($id !== null && $id !== $current) {
            $this->paymentMethods->assertAttached($id, (string) $customer->id, 'invoice_settings[default_payment_method]');
        }
    }

    /**
     * Nested objects merge key by key; null unsets. Metadata keys with an empty value are removed.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, Customer $customer): array
    {
        if (is_array($data['address'] ?? null)) {
            $data['address'] = Countries::normalizeAddress($data['address']);
        }

        if (is_array($data['shipping']['address'] ?? null)) {
            $data['shipping']['address'] = Countries::normalizeAddress($data['shipping']['address']);
        }

        foreach (self::NESTED as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $data[$key] = $data[$key] === null ? null : $this->merge($customer->{$key} ?? [], $data[$key]);
        }

        if (array_key_exists('metadata', $data)) {
            $data['metadata'] = in_array($data['metadata'], [null, []], true) ? [] : Metadata::capped(array_map('strval', array_filter(
                array_merge($customer->metadata ?? [], $data['metadata']),
                fn ($value) => $value !== null && $value !== '',
            )));
        }

        if (array_key_exists('preferred_locales', $data)) {
            $data['preferred_locales'] ??= [];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function merge(array $current, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if (is_array($value) && ! array_is_list($value) && is_array($current[$key] ?? null)) {
                $value = $this->merge($current[$key], $value);
            }

            $current[$key] = $value;
        }

        return $current;
    }

    private function defaultCurrency(): string
    {
        return strtolower($this->context->account()->settings['default_currency'] ?? config('billing.default_currency', 'usd'));
    }
}
