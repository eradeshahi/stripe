<?php

namespace App\Billing\Import;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CustomerService;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\PriceService;
use App\Billing\Services\ProductService;
use App\Billing\Support\BillingContext;
use App\Models\Customer;
use App\Models\ImportMapping;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Copies a Stripe account's catalog, customers and live subscriptions into the active account + mode.
 *
 * - Read only on Stripe: only GET requests, so a failed or partial import changes nothing there.
 * - Re-runnable: every imported object is recorded in import_mappings and skipped next time.
 * - Mode-safe: an object whose livemode differs from the target mode stops the import (no test data in live).
 * - No double billing: a subscription is copied with its current period and no invoice; this engine bills from
 *   current_period_end on. Cancel it in Stripe at period end (cancel_at_period_end) so only one system renews it.
 * - What cannot be copied faithfully (metered prices, discounts, tax rates, statuses other than active/trialing)
 *   is skipped with a reason rather than approximated, because an approximation would change what customers pay.
 */
class StripeImporter
{
    private const API = 'https://api.stripe.com/v1/';

    /** @var array<string, array{imported: int, existing: int, skipped: int}> */
    private array $counts = [];

    /** @var list<string> */
    private array $skipped = [];

    private string $key = '';

    public function __construct(
        private readonly ProductService $products,
        private readonly PriceService $prices,
        private readonly CustomerService $customers,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
    ) {}

    /**
     * Runs inside the active billing context. With $dryRun everything is created and then rolled back, so the
     * report shows exactly what an import would do, validation included.
     *
     * @return array{counts: array<string, array{imported: int, existing: int, skipped: int}>, skipped: list<string>}
     */
    public function run(string $key, bool $dryRun = false): array
    {
        $this->key = $key;
        $this->counts = [];
        $this->skipped = [];

        DB::beginTransaction();

        try {
            foreach ($this->list('products') as $product) {
                $this->import('product', $product, fn () => $this->product($product));
            }

            foreach ($this->list('prices', ['expand[]' => 'data.tiers']) as $price) {
                $this->import('price', $price, fn () => $this->price($price));
            }

            foreach ($this->list('customers') as $customer) {
                $this->import('customer', $customer, fn () => $this->customer($customer));
            }

            foreach ($this->list('subscriptions', ['status' => 'all']) as $subscription) {
                $this->import('subscription', $subscription, fn () => $this->subscription($subscription));
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return ['counts' => $this->counts, 'skipped' => $this->skipped];
    }

    /** @param  callable(): (string|null)  $create  returns the local id, or null after skip() */
    private function import(string $object, array $source, callable $create): void
    {
        $this->counts[$object] ??= ['imported' => 0, 'existing' => 0, 'skipped' => 0];

        if ((bool) ($source['livemode'] ?? false) !== $this->context->livemode()) {
            throw new RuntimeException("{$source['id']} is a ".(($source['livemode'] ?? false) ? 'live' : 'test').'-mode object; import into the same mode (--live) with a matching key.');
        }

        if ($this->localId($source['id']) !== null) {
            $this->counts[$object]['existing']++;

            return;
        }

        try {
            $local = DB::transaction($create);
        } catch (ValidationException|BillingException $e) {
            $local = null;
            $this->skip($source['id'], 'rejected: '.($e instanceof ValidationException ? implode(' ', Arr::flatten($e->errors())) : $e->getMessage()));
        }

        if ($local === null) {
            $this->counts[$object]['skipped']++;

            return;
        }

        ImportMapping::create(['source' => 'stripe', 'object' => $object, 'source_id' => $source['id'], 'local_id' => $local]);
        $this->counts[$object]['imported']++;
    }

    private function product(array $p): string
    {
        return $this->products->create(array_filter([
            'id' => $p['id'],
            'name' => $p['name'],
            'active' => $p['active'] ?? true,
            'description' => $p['description'] ?? null,
            'metadata' => $p['metadata'] ?: null,
            'unit_label' => $p['unit_label'] ?? null,
            'url' => $p['url'] ?? null,
        ], fn ($v) => $v !== null))->id;
    }

    private function price(array $p): ?string
    {
        $product = $this->localId(is_array($p['product']) ? $p['product']['id'] : $p['product']);

        if ($product === null) {
            return $this->skip($p['id'], 'its product was not imported');
        }

        if (($p['recurring']['usage_type'] ?? null) === 'metered') {
            return $this->skip($p['id'], 'metered price: create a billing meter and the price here, then point usage at it');
        }

        if (($p['custom_unit_amount'] ?? null) !== null) {
            return $this->skip($p['id'], 'customer-chosen amount (custom_unit_amount) is not supported');
        }

        $tiers = array_map(fn (array $tier) => array_filter([
            'up_to' => $tier['up_to'] ?? 'inf',
            'unit_amount' => $tier['unit_amount'] ?? null,
            'flat_amount' => $tier['flat_amount'] ?? null,
        ], fn ($v) => $v !== null), $p['tiers'] ?? []);

        $input = array_filter([
            'product' => $product,
            'currency' => $p['currency'],
            'billing_scheme' => $p['billing_scheme'] ?? null,
            'unit_amount' => $p['billing_scheme'] === 'tiered' ? null : ($p['unit_amount'] ?? null),
            'unit_amount_decimal' => $p['billing_scheme'] === 'tiered' || isset($p['unit_amount']) ? null : ($p['unit_amount_decimal'] ?? null),
            'tiers_mode' => $p['tiers_mode'] ?? null,
            'tiers' => $tiers ?: null,
            'transform_quantity' => $p['transform_quantity'] ?? null,
            'recurring' => isset($p['recurring']) ? ['interval' => $p['recurring']['interval'], 'interval_count' => $p['recurring']['interval_count'] ?? 1] : null,
            'lookup_key' => $p['lookup_key'] ?? null,
            'nickname' => $p['nickname'] ?? null,
            'tax_behavior' => $p['tax_behavior'] ?? null,
            'metadata' => $p['metadata'] ?: null,
        ], fn ($v) => $v !== null);

        return $this->prices->create($input, (bool) ($p['active'] ?? true))->id;
    }

    private function customer(array $c): ?string
    {
        if (($c['test_clock'] ?? null) !== null) {
            return $this->skip($c['id'], 'attached to a Stripe test clock');
        }

        $address = fn (?array $a) => $a === null ? null : array_filter(Arr::only($a, ['line1', 'line2', 'city', 'state', 'postal_code', 'country']), fn ($v) => $v !== null);

        return $this->customers->create(array_filter([
            'email' => $c['email'] ?? null,
            'name' => $c['name'] ?? null,
            'phone' => $c['phone'] ?? null,
            'description' => $c['description'] ?? null,
            'address' => $address($c['address'] ?? null) ?: null,
            'preferred_locales' => ($c['preferred_locales'] ?? []) ?: null,
            'tax_exempt' => $c['tax_exempt'] ?? null,
            'metadata' => $c['metadata'] ?: null,
            'currency' => $c['currency'] ?? null,
            'balance' => ($c['balance'] ?? 0) !== 0 && isset($c['currency']) ? $c['balance'] : null,
        ], fn ($v) => $v !== null))->id;
    }

    private function subscription(array $s): ?string
    {
        $status = SubscriptionStatus::tryFrom($s['status']);

        if (! in_array($status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            return $this->skip($s['id'], "status {$s['status']}: only active and trialing subscriptions move; settle or end it in Stripe");
        }

        $customer = $this->localId($s['customer']);

        if ($customer === null) {
            return $this->skip($s['id'], 'its customer was not imported');
        }

        if (! empty($s['discounts']) || ! empty($s['discount'])) {
            return $this->skip($s['id'], 'has a discount: recreate the coupon here and import it by hand');
        }

        if (! empty($s['default_tax_rates']) || ($s['automatic_tax']['enabled'] ?? false)) {
            return $this->skip($s['id'], 'uses tax rates or automatic tax: configure tax here first and import it by hand');
        }

        $items = [];

        foreach ($s['items']['data'] as $item) {
            $price = $this->localId($item['price']['id']);

            if ($price === null || ! empty($item['tax_rates']) || ! empty($item['discounts'])) {
                return $this->skip($s['id'], "item {$item['id']}: its price was not imported or it carries tax rates or discounts");
            }

            $items[] = ['price_id' => $price, 'quantity' => $item['quantity'] ?? 1, 'metadata' => $item['metadata'] ?: null];
        }

        // API versions since 2025-03-31 keep the period on the items.
        $period = fn (string $key) => CarbonImmutable::createFromTimestamp($s[$key] ?? $s['items']['data'][0][$key]);
        $at = fn (?int $ts) => $ts === null ? null : CarbonImmutable::createFromTimestamp($ts);
        $currency = Price::query()->whereKey($items[0]['price_id'])->value('currency');

        $customerModel = Customer::query()->findOrFail($customer);

        if ($customerModel->currency === null) {
            $customerModel->update(['currency' => $currency]);
        }

        $subscription = Subscription::create([
            'customer_id' => $customer,
            'status' => $status,
            'collection_method' => $s['collection_method'],
            'days_until_due' => $s['days_until_due'] ?? null,
            'currency' => $currency,
            'start_date' => $at($s['start_date']),
            'billing_cycle_anchor' => $at($s['billing_cycle_anchor']),
            'current_period_start' => $period('current_period_start'),
            'current_period_end' => $period('current_period_end'),
            'trial_start' => $at($s['trial_start'] ?? null),
            'trial_end' => $at($s['trial_end'] ?? null),
            'cancel_at' => $at($s['cancel_at'] ?? null),
            'cancel_at_period_end' => (bool) ($s['cancel_at_period_end'] ?? false),
            'canceled_at' => $at($s['canceled_at'] ?? null),
            'description' => $s['description'] ?? null,
            'metadata' => $s['metadata'] ?: null,
        ]);

        foreach ($items as $item) {
            SubscriptionItem::create($item + ['subscription_id' => $subscription->id]);
        }

        $this->events->record('customer.subscription.created', $subscription->refresh());

        return $subscription->id;
    }

    private function skip(string $id, string $reason): null
    {
        $this->skipped[] = "{$id}: {$reason}";

        return null;
    }

    private function localId(string $sourceId): ?string
    {
        return ImportMapping::query()->where('source', 'stripe')->where('source_id', $sourceId)->value('local_id');
    }

    /** @return Generator<int, array<string, mixed>> every object of a Stripe list, page by page */
    private function list(string $path, array $query = []): Generator
    {
        $after = null;

        do {
            $response = Http::withToken($this->key)->acceptJson()->timeout(30)->retry(3, 1000, throw: false)
                ->get(self::API.$path, $query + ['limit' => 100] + ($after ? ['starting_after' => $after] : []));

            if (! $response->successful()) {
                throw new RuntimeException("Stripe GET {$path} failed ({$response->status()}): ".($response->json('error.message') ?? 'no message'));
            }

            foreach ($response->json('data') as $object) {
                $after = $object['id'];

                yield $object;
            }
        } while ($response->json('has_more') === true);
    }
}
