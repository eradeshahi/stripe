<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Services\CouponService;
use App\Billing\Services\DiscountService;
use App\Billing\Services\MetricsService;
use App\Billing\Services\MetricsSnapshots;
use App\Billing\Services\SubscriptionService;
use App\Models\Coupon;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** MRR history replays customer-level discounts as invoices apply them: only while the subscription has none of its own. */
class CustomerDiscountHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([['REP50', 50, 'repeating'], ['CUST10', 10, 'forever'], ['SUB20', 20, 'forever']] as [$id, $percent, $duration]) {
            app(CouponService::class)->create(['id' => $id, 'percent_off' => $percent, 'duration' => $duration] + ($duration === 'repeating' ? ['duration_in_months' => 1] : []));
        }
    }

    private function redeem(string $coupon, $customer): void
    {
        app(DiscountService::class)->redeem(Coupon::findPublic($coupon), $customer);
    }

    public function test_the_trend_and_movements_follow_customer_discounts_that_no_subscription_event_lists(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-05 12:00'));
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $this->makePrice(['unit_amount' => 1000]));

        $this->travelTo(CarbonImmutable::parse('2026-07-10 12:00'));
        $this->redeem('REP50', $customer); // ends by itself on Aug 10, with no event
        $this->travelTo(CarbonImmutable::parse('2026-09-10 12:00'));
        $this->redeem('CUST10', $customer);
        $this->travelTo(CarbonImmutable::parse('2026-09-20 12:00'));
        app(SubscriptionService::class)->update($subscription, ['coupon' => 'SUB20', 'proration_behavior' => 'none']); // its own wins
        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00'));

        $trend = array_column(app(MetricsService::class)->overview('usd')['mrr_trend'], 'mrr', 'month');
        $this->assertSame([1000, 500, 1000, 800, 800], [$trend['2026-06'], $trend['2026-07'], $trend['2026-08'], $trend['2026-09'], $trend['2026-10']]);

        $movements = collect(app(MetricsService::class)->mrrMovements('usd', CarbonImmutable::parse('2026-06-01'), CarbonImmutable::now()))->keyBy('month');
        $this->assertSame([1000, 500, 0], [$movements['2026-06']['new'], $movements['2026-07']['contraction'], $movements['2026-07']['expansion']]);
        $this->assertSame([500, 1000], [$movements['2026-08']['expansion'], $movements['2026-08']['mrr']]);
        // Sep 10: 1000 -> 900 (CUST10); Sep 20: 900 -> 800 (SUB20 replaces it).
        $this->assertSame([200, 800], [$movements['2026-09']['contraction'], $movements['2026-09']['mrr']]);
    }

    public function test_a_customer_discount_outdates_the_cached_overview(): void
    {
        config(['billing.metrics.max_stale_seconds' => 0]);
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer, $this->makePrice(['unit_amount' => 1000]));
        $this->assertSame(1000, app(MetricsSnapshots::class)->overview('usd')['mrr']);

        $this->redeem('CUST10', $customer);
        $this->assertSame(900, app(MetricsSnapshots::class)->overview('usd')['mrr']);

        app(DiscountService::class)->removeCustomerDiscount($customer);
        $this->assertSame(1000, app(MetricsSnapshots::class)->overview('usd')['mrr']);
    }
}
