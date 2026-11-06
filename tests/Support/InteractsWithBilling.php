<?php

namespace Tests\Support;

use App\Billing\Services\SubscriptionService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Price;
use App\Models\Product;
use App\Models\Subscription;

/**
 * Every test starts inside a default test-mode account context, so models can be created directly.
 * Use inMode()/createAccount() to reach other accounts or live mode.
 */
trait InteractsWithBilling
{
    protected ?Account $billingAccount = null;

    /** @var array<string, string> */
    private array $billingKeys = [];

    protected function setUpInteractsWithBilling(): void
    {
        $this->billingAccount = null;
        $this->billingKeys = [];
        $this->billingAccount();
    }

    protected function billingAccount(): Account
    {
        if (! $this->billingAccount) {
            $this->billingAccount = $this->createAccount('Acme');
            app(BillingContext::class)->activate($this->billingAccount, false);
        }

        return $this->billingAccount;
    }

    protected function createAccount(string $name = 'Other Co'): Account
    {
        return Account::create(['name' => $name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.com']);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    protected function inMode(bool $livemode, callable $fn, ?Account $account = null): mixed
    {
        return app(BillingContext::class)->runAs($account ?? $this->billingAccount(), $livemode, $fn);
    }

    /** @return array<string, string> */
    protected function apiHeaders(bool $livemode = false, ?Account $account = null): array
    {
        $account ??= $this->billingAccount();
        $cache = $account->id.($livemode ? ':live' : ':test');

        $this->billingKeys[$cache] ??= ApiKey::issue($account, $livemode)->plaintext;

        return ['Authorization' => 'Bearer '.$this->billingKeys[$cache]];
    }

    /**
     * @param  array<string, string>  $scopes  e.g. ['customers' => 'read']
     * @return array<string, string>
     */
    protected function restrictedHeaders(array $scopes, bool $livemode = false, ?Account $account = null): array
    {
        $key = ApiKey::issue($account ?? $this->billingAccount(), $livemode, ApiKey::RESTRICTED, scopes: $scopes);

        return ['Authorization' => 'Bearer '.$key->plaintext];
    }

    /** @param  array<string, mixed>  $attributes */
    protected function makeCustomer(array $attributes = []): Customer
    {
        return Customer::create($attributes + ['name' => 'Jenny Rosen', 'email' => 'jenny@example.com']);
    }

    /** An external (token) payment method, attached to $customer when given. */
    protected function makePaymentMethod(?Customer $customer = null, array $attributes = []): PaymentMethod
    {
        return PaymentMethod::create($attributes + [
            'customer_id' => $customer?->id,
            'type' => 'external',
            'provider' => 'external',
            'provider_reference' => 'tok_'.uniqid(),
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function makeProduct(array $attributes = []): Product
    {
        return Product::create($attributes + ['name' => 'Pro plan']);
    }

    /** @param  array<string, mixed>  $attributes  `product` may be a Product or id; defaults to a new product */
    protected function makePrice(array $attributes = []): Price
    {
        $product = $attributes['product'] ?? $attributes['product_id'] ?? $this->makeProduct();
        unset($attributes['product'], $attributes['product_id']);

        return Price::create($attributes + [
            'product_id' => $product instanceof Product ? $product->id : $product,
            'currency' => 'usd',
            'unit_amount' => 1000,
            'type' => 'recurring',
            'recurring_interval' => 'month',
            'recurring_interval_count' => 1,
            'usage_type' => 'licensed',
        ]);
    }

    /**
     * Defaults to an active send_invoice subscription (no payment provider involved).
     *
     * @param  Price|list<array{price: string, quantity?: int|null}>|null  $items
     * @param  array<string, mixed>  $options  passed to SubscriptionService::create()
     */
    protected function makeSubscription(?Customer $customer = null, Price|array|null $items = null, array $options = []): Subscription
    {
        $items ??= $this->makePrice();
        $items = $items instanceof Price ? [['price' => $items->id, 'quantity' => 1]] : $items;

        return app(SubscriptionService::class)->create(
            $customer ?? $this->makeCustomer(),
            $items,
            $options + ['collection_method' => 'send_invoice', 'payment_behavior' => 'allow_incomplete'],
        );
    }
}
