<?php

namespace Tests\Feature\Import;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Product;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class StripeImportTest extends TestCase
{
    private CarbonImmutable $now;

    /** @var array<string, list<array<string, mixed>>> */
    private array $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-11-15 09:00:00');
        $this->travelTo($this->now);
        config(['billing.import.stripe_key' => 'rk_test_readonly']);

        $period = ['current_period_start' => $this->now->subDays(10)->getTimestamp(), 'current_period_end' => $this->now->addDays(20)->getTimestamp()];
        $sub = fn (string $id, string $status, array $extra = []) => $extra + [
            'id' => $id, 'object' => 'subscription', 'livemode' => false, 'status' => $status, 'customer' => 'cus_1',
            'collection_method' => 'charge_automatically', 'start_date' => $period['current_period_start'],
            'billing_cycle_anchor' => $period['current_period_start'], 'cancel_at_period_end' => false, 'metadata' => ['plan' => 'pro'],
            'discounts' => [], 'default_tax_rates' => [], 'automatic_tax' => ['enabled' => false],
            'items' => ['data' => [$period + ['id' => "si_{$id}", 'price' => ['id' => 'price_month'], 'quantity' => 2, 'metadata' => [], 'tax_rates' => [], 'discounts' => []]]],
        ];

        $this->stripe = [
            'products' => [
                ['id' => 'prod_Pro', 'livemode' => false, 'name' => 'Pro', 'active' => true, 'metadata' => ['tier' => 'pro']],
                ['id' => 'prod_Api', 'livemode' => false, 'name' => 'API calls', 'active' => true, 'metadata' => []],
            ],
            'prices' => [
                ['id' => 'price_month', 'livemode' => false, 'product' => 'prod_Pro', 'currency' => 'usd', 'billing_scheme' => 'per_unit', 'unit_amount' => 2900, 'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'], 'active' => true, 'lookup_key' => 'pro_monthly', 'metadata' => []],
                ['id' => 'price_tiers', 'livemode' => false, 'product' => 'prod_Api', 'currency' => 'usd', 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'unit_amount' => null, 'tiers' => [['up_to' => 10, 'unit_amount' => 100, 'flat_amount' => null], ['up_to' => null, 'unit_amount' => 50, 'flat_amount' => null]], 'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'], 'active' => true, 'metadata' => []],
                ['id' => 'price_metered', 'livemode' => false, 'product' => 'prod_Api', 'currency' => 'usd', 'billing_scheme' => 'per_unit', 'unit_amount' => 1, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered'], 'active' => true, 'metadata' => []],
            ],
            'customers' => [
                ['id' => 'cus_1', 'livemode' => false, 'email' => 'jenny@example.com', 'name' => 'Jenny', 'currency' => 'usd', 'balance' => -500, 'metadata' => [], 'address' => ['country' => 'de', 'city' => 'Berlin', 'line1' => null]],
                ['id' => 'cus_clock', 'livemode' => false, 'email' => 'clock@example.com', 'test_clock' => 'clock_1', 'metadata' => []],
            ],
            'subscriptions' => [
                $sub('sub_active', 'active'),
                $sub('sub_late', 'past_due'),
                $sub('sub_discounted', 'active', ['discounts' => ['di_1']]),
            ],
        ];

        Http::fake(function (Request $request) {
            $list = $this->stripe[substr((string) parse_url($request->url(), PHP_URL_PATH), 4)];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            // One object per page, so every list pages through starting_after.
            $offset = isset($query['starting_after']) ? array_search($query['starting_after'], array_column($list, 'id'), true) + 1 : 0;

            return Http::response(['object' => 'list', 'data' => array_slice($list, $offset, 1), 'has_more' => $offset + 1 < count($list)]);
        });
    }

    private function import(array $options = []): PendingCommand
    {
        return $this->artisan('billing:import:stripe', ['account' => $this->billingAccount()->id] + $options);
    }

    public function test_imports_catalog_customers_and_active_subscriptions_then_bills_from_the_period_end(): void
    {
        $this->import(['--dry-run' => true])->expectsOutputToContain('Dry run: nothing was saved.')->assertSuccessful();
        $this->assertSame(0, Product::query()->count());

        $this->import()
            ->expectsOutputToContain('price_metered: metered price')
            ->expectsOutputToContain('cus_clock: attached to a Stripe test clock')
            ->expectsOutputToContain('sub_late: status past_due')
            ->expectsOutputToContain('sub_discounted: has a discount')
            ->assertSuccessful();

        $this->assertTrue(Product::query()->whereKey('prod_Pro')->exists());
        $this->assertSame(2, Price::query()->count());
        $customer = Customer::query()->where('email', 'jenny@example.com')->firstOrFail();
        $this->assertSame(-500, $customer->balance);
        $this->assertSame('DE', $customer->address['country']);

        $subscription = Subscription::query()->sole();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($subscription->current_period_end->eq($this->now->addDays(20)));
        $this->assertSame(0, Invoice::query()->count(), 'the period Stripe already billed is not billed again');
        $this->assertTrue(collect(Http::recorded())->every(fn (array $pair) => $pair[0]->method() === 'GET'));

        // Re-running changes nothing.
        $this->import()->assertSuccessful();
        $this->assertSame(1, Subscription::query()->count());
        $this->assertSame(1, Customer::query()->count());

        // The engine takes over at the period end: 2 × 29.00, less the 5.00 credit carried over.
        $this->travelTo($this->now->addDays(20)->addMinute());
        app(BillingEngine::class)->run();
        $renewal = Invoice::query()->where('billing_reason', BillingReason::SubscriptionCycle)->sole();
        $this->assertSame(5800, $renewal->total);
        $this->assertSame(5300, $renewal->amount_due);
    }

    public function test_refuses_objects_and_keys_of_the_other_mode(): void
    {
        $this->stripe['products'][1]['livemode'] = true;

        $this->expectExceptionMessage('prod_Api is a live-mode object');
        $this->import()->run();
    }

    public function test_refuses_a_key_of_the_other_mode(): void
    {
        $this->import(['--live' => true])->expectsOutputToContain('must be a live-mode Stripe key')->assertFailed();
        $this->assertSame(0, Product::query()->count());
    }
}
