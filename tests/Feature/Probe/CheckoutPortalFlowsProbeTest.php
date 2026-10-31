<?php

namespace Tests\Feature\Probe;

use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use Tests\TestCase;

class CheckoutPortalFlowsProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    private function checkout(array $params): array
    {
        return $this->postJson('/v1/checkout/sessions', $params + [
            'mode' => 'subscription',
            'success_url' => 'https://shop.example.com/done',
        ], $this->apiHeaders())->assertOk()->json();
    }

    private function clockCustomer(int $frozen): string
    {
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $frozen], $this->apiHeaders())->assertOk()->json('id');

        return $this->postJson('/v1/customers', ['email' => 'clock@example.com', 'test_clock' => $clock], $this->apiHeaders())->assertOk()->json('id');
    }

    private function portalCookie(string $customer, array $params = []): string
    {
        $url = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer] + $params, $this->apiHeaders())->assertOk()->json('url');

        return $this->get($url)->assertRedirect()->getCookie('portal_session')->getValue();
    }

    private function switchConfiguration(Price $from, Price $to, array $update = []): string
    {
        return $this->postJson('/v1/billing_portal/configurations', ['features' => ['subscription_update' => $update + [
            'enabled' => true,
            'default_allowed_updates' => ['price'],
            'products' => [['product' => $from->product_id, 'prices' => [$from->id]], ['product' => $to->product_id, 'prices' => [$to->id]]],
        ]]], $this->apiHeaders())->assertOk()->json('id');
    }

    public function test_hosted_checkout_for_a_test_clock_customer_starts_the_subscription_at_the_clock_time(): void
    {
        $frozen = now()->subDays(30)->startOfSecond();
        $customer = $this->clockCustomer($frozen->getTimestamp());
        $session = $this->checkout(['customer' => $customer, 'line_items' => [['price' => $this->makePrice()->id]], 'subscription_data' => ['trial_period_days' => 7]]);

        $this->post($session['url'])->assertRedirect('https://shop.example.com/done');

        $subscription = Subscription::query()->findOrFail(CheckoutSession::query()->findOrFail($session['id'])->subscription_id);
        $this->assertSame($frozen->getTimestamp(), $subscription->start_date->getTimestamp());
    }

    public function test_portal_plan_change_for_a_test_clock_customer_prorates_at_the_clock_time(): void
    {
        $basic = $this->makePrice(['unit_amount' => 1000]);
        $pro = $this->makePrice(['unit_amount' => 3000]);
        $frozen = now()->addDays(15)->startOfSecond();
        $customerId = $this->clockCustomer(now()->getTimestamp());
        $subscription = $this->makeSubscription(Customer::query()->findOrFail($customerId), $basic);
        $this->postJson("/v1/test_helpers/test_clocks/{$this->clockOf($customerId)}/advance", ['frozen_time' => $frozen->getTimestamp()], $this->apiHeaders())->assertOk();

        $cookie = $this->portalCookie($customerId, ['configuration' => $this->switchConfiguration($basic, $pro)]);
        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $pro->id])->assertRedirect('/portal');

        $credit = InvoiceItem::query()->where('subscription_id', $subscription->id)->where('amount', '<', 0)->firstOrFail();
        $this->assertGreaterThan(-1000, $credit->amount, 'Half the period has passed on the clock, but the full period was credited.');
    }

    public function test_checkout_promotion_code_minimum_amount_counts_one_time_line_items(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 10, 'duration' => 'once'], $this->apiHeaders())->json('id');
        $this->postJson('/v1/promotion_codes', ['promotion' => ['type' => 'coupon', 'coupon' => $coupon], 'code' => 'MIN30', 'restrictions' => ['minimum_amount' => 3000, 'minimum_amount_currency' => 'usd']], $this->apiHeaders())->assertOk();
        $setup = $this->makePrice(['type' => 'one_time', 'unit_amount' => 2000, 'recurring_interval' => null, 'recurring_interval_count' => null]);
        $session = $this->checkout(['allow_promotion_codes' => true, 'line_items' => [['price' => $this->makePrice()->id], ['price' => $setup->id]]]);

        $this->post($session['url'], ['email' => 'buyer@example.com', 'promotion_code' => 'MIN30']);

        $this->assertSame(2700, CheckoutSession::query()->findOrFail($session['id'])->amount_total);
    }

    public function test_trial_checkout_with_a_one_time_item_reports_the_amount_due_today(): void
    {
        $setup = $this->makePrice(['type' => 'one_time', 'unit_amount' => 500, 'recurring_interval' => null, 'recurring_interval_count' => null]);
        $session = $this->checkout(['line_items' => [['price' => $this->makePrice()->id], ['price' => $setup->id]], 'subscription_data' => ['trial_period_days' => 7]]);

        $this->post($session['url'], ['email' => 'buyer@example.com']);

        $this->assertSame(CheckoutSession::query()->findOrFail($session['id'])->amount_total, $session['amount_total']);
    }

    public function test_portal_plan_change_ends_the_trial_when_trial_update_behavior_is_end_trial(): void
    {
        $basic = $this->makePrice(['unit_amount' => 1000]);
        $pro = $this->makePrice(['unit_amount' => 3000]);
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $basic, ['trial_period_days' => 14]);
        $config = $this->switchConfiguration($basic, $pro, ['trial_update_behavior' => 'end_trial']);

        $this->withCookie('portal_session', $this->portalCookie($customer->id, ['configuration' => $config]))
            ->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $pro->id])->assertRedirect('/portal');

        $this->assertNotSame('trialing', $subscription->refresh()->status->value);
    }

    public function test_hosted_checkout_stops_waiting_for_payment_once_the_subscription_expired(): void
    {
        $session = $this->checkout(['line_items' => [['price' => $this->makePrice()->id]]]);
        $this->post($session['url'], ['email' => 'buyer@example.com']);

        $this->travel(24)->hours();
        app(BillingEngine::class)->run();
        $this->assertSame('incomplete_expired', Subscription::query()->firstOrFail()->status->value);

        $this->get($session['url'])->assertDontSee('Waiting for your payment');
    }

    public function test_portal_invoice_history_links_still_open_after_thirty_days(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        $invoice = Invoice::query()->findOrFail($subscription->latest_invoice_id);
        app(InvoiceService::class)->recordPayment($invoice, ['out_of_band' => true]);

        $this->travel(40)->days();
        $page = $this->withCookie('portal_session', $this->portalCookie($customer->id))->get('/portal')->assertOk();
        preg_match('#href="([^"]*/i/[^"]+)"#', $page->getContent(), $link);

        $this->get($link[1])->assertOk();
    }

    public function test_checkout_line_items_reflect_the_applied_discount(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 20, 'duration' => 'forever'], $this->apiHeaders())->json('id');
        $session = $this->checkout(['line_items' => [['price' => $this->makePrice()->id]], 'discounts' => [['coupon' => $coupon]]]);
        $this->assertSame(800, $session['amount_total']);

        $line = $this->getJson("/v1/checkout/sessions/{$session['id']}/line_items", $this->apiHeaders())->assertOk()->json('data.0');

        $this->assertSame([200, 800], [$line['amount_discount'], $line['amount_total']]);
    }

    public function test_portal_cancel_flow_is_rejected_for_a_subscription_that_cannot_be_canceled(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        $this->deleteJson("/v1/subscriptions/{$subscription->id}", [], $this->apiHeaders())->assertOk();
        $config = $this->postJson('/v1/billing_portal/configurations', ['features' => ['subscription_cancel' => ['enabled' => true]]], $this->apiHeaders())->json('id');

        $this->postJson('/v1/billing_portal/sessions', [
            'customer' => $customer->id,
            'configuration' => $config,
            'flow_data' => ['type' => 'subscription_cancel', 'subscription_cancel' => ['subscription' => $subscription->id]],
        ], $this->apiHeaders())->assertStatus(400);
    }

    public function test_checkout_create_response_matches_the_retrieved_session(): void
    {
        $session = $this->checkout(['line_items' => [['price' => $this->makePrice()->id]]]);
        $retrieved = $this->getJson("/v1/checkout/sessions/{$session['id']}", $this->apiHeaders())->json();

        $this->assertSame([$retrieved['ui_mode'], $retrieved['total_details']], [$session['ui_mode'], $session['total_details']]);
    }

    private function clockOf(string $customer): string
    {
        return Customer::query()->findOrFail($customer)->test_clock_id;
    }
}
