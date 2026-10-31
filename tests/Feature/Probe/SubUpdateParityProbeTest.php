<?php

namespace Tests\Feature\Probe;

use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class SubUpdateParityProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:00'));
    }

    private function change(Subscription $subscription, array $params)
    {
        return $this->postJson("/v1/subscriptions/{$subscription->id}", $params, $this->apiHeaders());
    }

    private function billed(Subscription $subscription): int
    {
        return (int) Invoice::query()->where('subscription_id', $subscription->id)->sum('total');
    }

    public function test_update_accepts_add_invoice_items(): void
    {
        $subscription = $this->makeSubscription();
        $setup = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'unit_amount' => 500]);

        $this->change($subscription, ['add_invoice_items' => [['price' => $setup->id]]])->assertOk();

        $this->assertSame(500, (int) InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->sum('amount'));
    }

    public function test_credit_for_the_old_price_ignores_a_coupon_added_in_the_same_update(): void
    {
        $subscription = $this->makeSubscription(); // 1000/month, invoiced in full
        Coupon::create(['public_id' => 'HALF', 'name' => 'Half', 'percent_off' => 50, 'duration' => 'forever']);

        $this->change($subscription, [
            'items' => [['id' => $subscription->items->first()->id, 'price' => $this->makePrice(['unit_amount' => 2000])->id]],
            'coupon' => 'HALF',
            'proration_behavior' => 'always_invoice',
        ])->assertOk();

        // Unused 1000 credited, 2000 at 50% off charged: nothing owed.
        $this->assertSame(1000, $this->billed($subscription));
    }

    public function test_discounts_entry_with_an_existing_discount_id_keeps_that_discount(): void
    {
        Coupon::create(['public_id' => 'HALF', 'name' => 'Half', 'percent_off' => 50, 'duration' => 'forever']);
        Coupon::create(['public_id' => 'TEN', 'name' => 'Ten', 'amount_off' => 100, 'currency' => 'usd', 'duration' => 'forever']);
        $subscription = $this->makeSubscription(options: ['coupon' => 'HALF']);
        $existing = $subscription->discounts()->firstOrFail()->id;

        $response = $this->change($subscription, ['discounts' => [['discount' => $existing], ['coupon' => 'TEN']]]);

        $this->assertContains($existing, $response->json('discounts') ?? []);
    }

    public function test_reactivating_a_subscription_clears_its_cancellation_details(): void
    {
        $subscription = $this->makeSubscription();
        $this->change($subscription, ['cancel_at_period_end' => true, 'cancellation_details' => ['feedback' => 'too_expensive']])->assertOk();

        $this->change($subscription, ['cancel_at_period_end' => false])->assertOk()
            ->assertJsonPath('cancellation_details.reason', null)
            ->assertJsonPath('cancellation_details.feedback', null);
    }

    public function test_resume_with_unchanged_anchor_bills_only_the_stub_after_the_pause_credit(): void
    {
        $subscription = $this->makeSubscription(); // 1000 for Jan 1 - Feb 1
        $this->postJson("/v1/subscriptions/{$subscription->id}/pause", [], $this->apiHeaders())->assertOk();
        $this->travel(5)->days();

        $this->postJson("/v1/subscriptions/{$subscription->id}/resume", ['billing_cycle_anchor' => 'unchanged'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('current_period_end', CarbonImmutable::parse('2027-02-01')->timestamp);

        $this->assertSame(839, $this->billed($subscription)); // 1000 - 1000 pause credit + 26/31 stub
    }

    public function test_canceling_now_keeps_a_merchant_created_pending_invoice_item(): void
    {
        $subscription = $this->makeSubscription();
        $item = $this->postJson('/v1/invoiceitems', [
            'customer' => $subscription->customer_id, 'subscription' => $subscription->id, 'amount' => 700, 'currency' => 'usd', 'description' => 'Onboarding',
        ], $this->apiHeaders())->assertOk()->json('id');

        $this->deleteJson("/v1/subscriptions/{$subscription->id}", [], $this->apiHeaders())->assertOk();

        $this->assertNotNull(InvoiceItem::query()->find($item));
    }
}
