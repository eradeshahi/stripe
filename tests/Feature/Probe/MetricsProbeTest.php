<?php

namespace Tests\Feature\Probe;

use App\Billing\Services\CouponService;
use App\Billing\Services\DiscountService;
use App\Billing\Services\MetricsService;
use App\Billing\Services\SubscriptionService;
use App\Models\Coupon;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MetricsProbeTest extends TestCase
{
    private function metrics(): MetricsService
    {
        return app(MetricsService::class);
    }

    private function subscribeViaApi(array $params): string
    {
        return $this->postJson('/v1/subscriptions', $params + [
            'customer' => $this->makeCustomer()->id, 'collection_method' => 'send_invoice', 'days_until_due' => 30,
        ], $this->apiHeaders())->assertOk()->json('id');
    }

    public function test_mrr_uses_the_subscription_discount_instead_of_stacking_the_customer_discount(): void
    {
        app(CouponService::class)->create(['id' => 'CUST50', 'percent_off' => 50, 'duration' => 'forever']);
        app(CouponService::class)->create(['id' => 'SUB20', 'percent_off' => 20, 'duration' => 'forever']);
        $customer = $this->makeCustomer();
        app(DiscountService::class)->redeem(Coupon::findPublic('CUST50'), $customer);

        $subscription = $this->makeSubscription($customer, $this->makePrice(['unit_amount' => 1000]), ['coupon' => 'SUB20']);

        $this->assertSame(800, $subscription->latestInvoice->fresh()->total);
        $this->assertSame(800, $this->metrics()->overview('usd')['mrr']);
    }

    public function test_mrr_subtracts_recurring_item_level_discounts(): void
    {
        app(CouponService::class)->create(['id' => 'ITEM50', 'percent_off' => 50, 'duration' => 'forever']);
        $price = $this->makePrice(['unit_amount' => 1000]);

        $this->subscribeViaApi(['items' => [['price' => $price->id, 'discounts' => [['coupon' => 'ITEM50']]]]]);

        $this->assertSame(500, Invoice::query()->sole()->total);
        $this->assertSame(500, $this->metrics()->overview('usd')['mrr']);
    }

    public function test_churn_rate_counts_reactivated_subscribers_in_the_denominator(): void
    {
        $subscriptions = app(SubscriptionService::class);
        $this->travelTo(CarbonImmutable::parse('2026-07-10 12:00'));
        $steady = $this->makeSubscription($this->makeCustomer(['email' => 'a@example.com']));
        $returning = $this->makeCustomer(['email' => 'b@example.com']);
        $subscriptions->cancel($this->makeSubscription($returning));

        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00'));
        $comeback = $this->makeSubscription($returning);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00'));
        $subscriptions->cancel($comeback);
        $subscriptions->cancel($steady);

        $overview = $this->metrics()->overview('usd');

        $this->assertSame([1, 2], [$overview['reactivated_subscribers'], $overview['churned_subscribers']]);
        $this->assertSame(100.0, $overview['churn_rate']);
    }

    public function test_mrr_history_applies_every_stacked_subscription_discount(): void
    {
        app(CouponService::class)->create(['id' => 'P10', 'percent_off' => 10, 'duration' => 'forever']);
        app(CouponService::class)->create(['id' => 'P50', 'percent_off' => 50, 'duration' => 'forever']);
        $this->travelTo(CarbonImmutable::parse('2026-09-05 12:00'));

        $this->subscribeViaApi(['items' => [['price' => $this->makePrice(['unit_amount' => 1000])->id]], 'discounts' => [['coupon' => 'P10'], ['coupon' => 'P50']]]);

        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00'));
        $trend = array_column($this->metrics()->overview('usd')['mrr_trend'], 'mrr', 'month');

        $this->assertSame([450, 450], [$trend['2026-09'], $trend['2026-10']]);
    }

    public function test_ar_aging_reports_open_invoices_in_a_currency_without_subscriptions(): void
    {
        $this->makeSubscription($this->makeCustomer());
        $customer = $this->makeCustomer();
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'eur'], $this->apiHeaders())->assertOk();
        $id = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'currency' => 'eur', 'collection_method' => 'send_invoice', 'days_until_due' => 1, 'pending_invoice_items_behavior' => 'include'], $this->apiHeaders())->assertOk()->json('id');
        $this->postJson("/v1/invoices/{$id}/finalize", [], $this->apiHeaders())->assertOk();
        $this->travelTo(now()->addDays(10));

        $aging = $this->metrics()->arAging('eur');

        $this->assertSame(['eur', 5000], [$aging['currency'], $aging['total']]);
    }
}
