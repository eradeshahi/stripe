<?php

namespace Tests\Feature\TestClocks;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\DnsResolver;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\TestClock;
use App\Models\WebhookDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestClocksTest extends TestCase
{
    private const START = '2025-01-15 12:00:00';

    private function frozen(string $modifier = ''): int
    {
        return CarbonImmutable::parse(self::START)->modify($modifier ?: 'now')->getTimestamp();
    }

    private function createClock(array $extra = []): string
    {
        return $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->frozen()] + $extra, $this->apiHeaders())
            ->assertOk()
            ->assertJsonPath('object', 'test_helpers.test_clock')
            ->assertJsonPath('status', 'ready')
            ->json('id');
    }

    /** @return array{0: string, 1: string} clock id, subscription id (first invoice already paid) */
    private function clockedSubscription(): array
    {
        $headers = $this->apiHeaders();
        $clock = $this->createClock();
        $customer = $this->postJson('/v1/customers', ['email' => 'c@example.com', 'test_clock' => $clock], $headers)->assertOk()->json('id');
        $price = $this->makePrice();

        $sub = $this->postJson('/v1/subscriptions', [
            'customer' => $customer,
            'items' => [['price' => $price->id, 'quantity' => 1]],
            'collection_method' => 'charge_automatically',
            'payment_behavior' => 'allow_incomplete',
        ], $headers)->assertOk()
            ->assertJsonPath('current_period_start', $this->frozen())
            ->assertJsonPath('current_period_end', $this->frozen('+1 month'));

        $this->postJson('/v1/invoices/'.$sub->json('latest_invoice').'/pay', ['payment_reference' => 'first'], $headers)->assertOk();

        return [$clock, $sub->json('id')];
    }

    public function test_clock_lifecycle_and_customer_attachment(): void
    {
        $headers = $this->apiHeaders();
        $clock = $this->createClock(['name' => 'Renewals']);

        $this->getJson("/v1/test_helpers/test_clocks/{$clock}", $headers)->assertOk()
            ->assertJsonPath('name', 'Renewals')
            ->assertJsonPath('frozen_time', $this->frozen())
            ->assertJsonPath('livemode', false)
            ->assertJsonPath('status_details', null);
        $this->getJson('/v1/test_helpers/test_clocks', $headers)->assertOk()->assertJsonCount(1, 'data');

        $customer = $this->postJson('/v1/customers', ['test_clock' => $clock], $headers)->assertOk()
            ->assertJsonPath('test_clock', $clock)
            ->json('id');
        $this->assertSame($this->frozen(), Customer::find($customer)->created_at->getTimestamp());

        $this->getJson("/v1/customers/{$customer}?expand[]=test_clock", $headers)->assertJsonPath('test_clock.object', 'test_helpers.test_clock');
        $this->getJson('/v1/customers', $headers)->assertJsonCount(0, 'data');
        $this->getJson("/v1/customers?test_clock={$clock}", $headers)->assertJsonCount(1, 'data');

        $this->postJson('/v1/customers', ['test_clock' => 'clock_missing'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'test_clock');
        config(['billing.test_clocks.max_customers' => 3]);
        foreach (range(1, 2) as $_) {
            $this->postJson('/v1/customers', ['test_clock' => $clock], $headers)->assertOk();
        }
        $this->postJson('/v1/customers', ['test_clock' => $clock], $headers)->assertStatus(400)->assertJsonPath('error.code', 'test_clock_limit_exceeded');

        $this->deleteJson("/v1/test_helpers/test_clocks/{$clock}", [], $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson("/v1/test_helpers/test_clocks/{$clock}", $headers)->assertStatus(404);
        $this->getJson("/v1/customers/{$customer}", $headers)->assertStatus(404);
        $this->assertTrue(Event::where('type', 'test_helpers.test_clock.deleted')->exists());
    }

    public function test_live_mode_rejects_test_clocks(): void
    {
        $live = $this->apiHeaders(livemode: true);

        $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->frozen()], $live)
            ->assertStatus(400)->assertJsonPath('error.code', 'test_clock_livemode_not_allowed');
        $this->getJson('/v1/test_helpers/test_clocks', $live)->assertStatus(400);
        $this->postJson('/v1/customers', ['test_clock' => 'clock_x'], $live)
            ->assertStatus(400)->assertJsonPath('error.code', 'test_clock_livemode_not_allowed');
    }

    public function test_advance_renews_then_goes_past_due_at_simulated_times(): void
    {
        $headers = $this->apiHeaders();
        [$clock, $subId] = $this->clockedSubscription();

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->frozen('+1 month +6 hours')], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('frozen_time', $this->frozen('+1 month +6 hours'));

        $renewal = Invoice::query()->where('subscription_id', $subId)->latest('id')->first();
        $this->assertSame($this->frozen('+1 month'), $renewal->created_at->getTimestamp());
        $this->assertSame(SubscriptionStatus::Active, Subscription::find($subId)->status);
        $this->assertSame(2, Event::where('type', 'invoice.payment_requested')->where('object_id', $renewal->id)->count());
        $this->assertTrue(Event::where('type', 'test_helpers.test_clock.advanced')->exists());

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->frozen('+1 month +2 days')], $headers)->assertOk();

        $this->assertSame(SubscriptionStatus::PastDue, Subscription::find($subId)->status);
        $this->assertGreaterThan(1, Event::where('type', 'invoice.payment_requested')->where('object_id', $renewal->id)->count());
        $this->assertTrue(Event::where('type', 'invoice.overdue')->where('object_id', $renewal->id)->exists());
    }

    public function test_webhooks_emitted_during_an_advance_far_ahead_of_wall_time_are_delivered(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        $this->travelTo(CarbonImmutable::parse(self::START)->subMonths(2));
        app(WebhookEndpointService::class)->create(['url' => 'https://hooks.example.com/billing', 'enabled_events' => ['invoice.*']]);
        [$clock] = $this->clockedSubscription();

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->frozen('+1 month +1 hour')], $this->apiHeaders())->assertOk();

        $this->assertSame(0, WebhookDelivery::where('status', '!=', 'succeeded')->count());
        $this->assertTrue(WebhookDelivery::whereRelation('event', 'type', 'invoice.payment_requested')->count() >= 2);
    }

    public function test_wall_time_engine_ignores_clock_customers(): void
    {
        [, $subId] = $this->clockedSubscription();
        $before = Subscription::find($subId)->current_period_end;

        app(BillingEngine::class)->run();

        $this->assertTrue(Subscription::find($subId)->current_period_end->equalTo($before));
        $this->assertSame(1, Invoice::query()->where('subscription_id', $subId)->count());
    }

    public function test_advance_rules(): void
    {
        $headers = $this->apiHeaders();
        [$clock] = $this->clockedSubscription();
        $url = "/v1/test_helpers/test_clocks/{$clock}/advance";

        $this->postJson($url, ['frozen_time' => $this->frozen()], $headers)->assertStatus(400)->assertJsonPath('error.param', 'frozen_time');
        $this->postJson($url, ['frozen_time' => $this->frozen('+3 months')], $headers)->assertStatus(400)->assertJsonPath('error.param', 'frozen_time');

        $this->postJson($url, ['frozen_time' => $this->frozen('+1 day')], $headers)->assertOk();
        TestClock::query()->whereKey($clock)->update(['status' => 'advancing']);
        $this->postJson($url, ['frozen_time' => $this->frozen('+2 days')], $headers)->assertStatus(400)->assertJsonPath('error.code', 'test_clock_not_ready');
    }
}
