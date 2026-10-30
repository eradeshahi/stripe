<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\CouponDuration;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\CouponService;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\MetricsService;
use App\Billing\Services\SubscriptionService;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MetricsServiceTest extends TestCase
{
    private function metrics(): MetricsService
    {
        return app(MetricsService::class);
    }

    private function subscribe(int $amount, string $interval = 'month', array $options = [], array $price = [], ?string $email = null): Subscription
    {
        $customer = $this->makeCustomer(['email' => $email ?? uniqid('c').'@example.com']);

        return $this->makeSubscription($customer, $this->makePrice($price + ['unit_amount' => $amount, 'recurring_interval' => $interval]), $options);
    }

    public function test_mrr_normalizes_intervals_and_ignores_trials_canceled_metered_and_other_tenants(): void
    {
        $this->subscribe(12000, 'year');
        $this->subscribe(3000);
        $this->subscribe(3000, 'month', price: ['recurring_interval_count' => 3]);
        $this->subscribe(5000, options: ['trial_period_days' => 7]);
        app(SubscriptionService::class)->cancel($this->subscribe(9000));
        $this->makeSubscription($this->makeCustomer(), [['price' => $this->makePrice(['usage_type' => 'metered', 'unit_amount' => 10])->id]]);

        $this->inMode(true, fn () => $this->subscribe(7000));
        $this->inMode(false, fn () => $this->subscribe(7000), $this->createAccount('Rival'));

        $overview = $this->metrics()->overview('usd');

        $this->assertSame(5000, $overview['mrr']);
        $this->assertSame(60000, $overview['arr']);
        $this->assertSame(3, $overview['active_subscribers']);
        $this->assertSame(1667, $overview['arpu']);
        $this->subscribe(999, price: ['currency' => 'eur']);
        $this->assertSame(['eur', 'usd'], collect($this->metrics()->currencies())->sort()->values()->all());
        $this->assertSame(999, $this->metrics()->overview('eur')['mrr']);
        $this->assertSame(5000, $this->metrics()->overview('usd')['mrr']);
    }

    public function test_recurring_discounts_reduce_mrr_but_one_time_discounts_do_not(): void
    {
        $coupons = app(CouponService::class);
        $coupons->create(['id' => 'HALF', 'percent_off' => 50, 'duration' => CouponDuration::Forever->value]);
        $coupons->create(['id' => 'ONCE', 'percent_off' => 100, 'duration' => CouponDuration::Once->value]);
        $coupons->create(['id' => 'OFF5', 'amount_off' => 500, 'currency' => 'usd', 'duration' => CouponDuration::Forever->value]);

        $this->subscribe(2000, options: ['coupon' => 'HALF']);
        $this->subscribe(2000, options: ['coupon' => 'ONCE']);
        $this->subscribe(2000, options: ['coupon' => 'OFF5']);

        $this->assertSame(1000 + 2000 + 1500, $this->metrics()->overview('usd')['mrr']);
    }

    public function test_trend_and_subscriber_movement_are_replayed_from_events(): void
    {
        $subscriptions = app(SubscriptionService::class);

        $this->travelTo(CarbonImmutable::parse('2026-08-10 12:00'));
        $first = $this->subscribe(2000);
        $this->travelTo(CarbonImmutable::parse('2026-09-10 12:00'));
        $this->subscribe(3000);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00'));
        $this->subscribe(1000);
        $subscriptions->cancel($first);

        $overview = $this->metrics()->overview('usd');
        $trend = array_column($overview['mrr_trend'], 'mrr', 'month');

        $this->assertCount(12, $overview['mrr_trend']);
        $this->assertSame([0, 2000, 5000, 4000], [$trend['2026-07'], $trend['2026-08'], $trend['2026-09'], $trend['2026-10']]);
        $this->assertSame(4000, $overview['mrr']);
        $this->assertSame([1, 1], [$overview['new_subscribers'], $overview['churned_subscribers']]);
        $this->assertSame(33.3, $overview['churn_rate']);
    }

    public function test_collections_overdue_invoices_and_upcoming_renewals(): void
    {
        $invoices = app(InvoiceService::class);

        $paid = $this->subscribe(2500);
        $invoices->recordPayment($paid->latestInvoice->fresh(), ['reference' => 'ref_1']);

        $late = $this->subscribe(4000, email: 'late@example.com');
        $late->latestInvoice->update(['due_date' => now()->subDay()]);
        $late->update(['status' => SubscriptionStatus::PastDue]);

        $soon = $this->subscribe(1500);
        $soon->update(['current_period_end' => now()->addDays(3)]);
        $this->subscribe(1500)->update(['current_period_end' => now()->addDays(3), 'cancel_at_period_end' => true]);
        $this->subscribe(1500)->update(['current_period_end' => now()->addDays(20)]);

        $overview = $this->metrics()->overview('usd');

        $this->assertSame(2500, $overview['revenue_30d']);
        $this->assertSame(1, $overview['past_due']['subscriptions']);
        $this->assertSame(['invoices' => 1, 'amount' => 4000], ['invoices' => $overview['past_due']['invoices'], 'amount' => $overview['past_due']['amount']]);
        $this->assertSame([1, 1500], [$overview['upcoming_renewals']['count'], $overview['upcoming_renewals']['amount']]);
        $this->assertSame(['late@example.com'], $this->metrics()->overdueInvoices()->with('customer')->get()->pluck('customer.email')->all());

        $this->travelTo(now()->addDays(31));
        $this->assertSame(0, $this->metrics()->overview('usd')['revenue_30d']);
    }
}
