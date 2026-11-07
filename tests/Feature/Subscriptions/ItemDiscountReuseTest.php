<?php

namespace Tests\Feature\Subscriptions;

use App\Billing\Services\CouponService;
use App\Billing\Services\InvoiceService;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** items[].discounts[][discount]=di_... keeps an item's discount, as discounts[][discount] does for the subscription. */
class ItemDiscountReuseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-01 00:00:00');
        app(CouponService::class)->create(['id' => 'HALF', 'percent_off' => 50, 'duration' => 'forever']);
        app(CouponService::class)->create(['id' => 'OFF100', 'amount_off' => 100, 'currency' => 'usd', 'duration' => 'forever']);
    }

    private function subscription(int $amount = 1000, array $options = []): Subscription
    {
        return $this->makeSubscription(null, [['price' => $this->makePrice(['unit_amount' => $amount])->id, 'quantity' => 1, 'discounts' => [['coupon' => 'HALF']]]], $options);
    }

    private function update(Subscription $subscription, array $params): TestResponse
    {
        return $this->postJson("/v1/subscriptions/{$subscription->id}", $params, $this->apiHeaders());
    }

    public function test_an_item_discount_named_by_id_is_kept_and_stacks_with_a_new_coupon(): void
    {
        $subscription = $this->subscription();
        $item = $subscription->items()->sole();
        $kept = Discount::query()->where('subscription_item_id', $item->id)->sole()->id;

        $discounts = $this->update($subscription, [
            'items' => [['id' => $item->id, 'discounts' => [['discount' => $kept], ['coupon' => 'OFF100']]]],
            'proration_behavior' => 'none',
        ])->assertOk()->json('items.data.0.discounts');

        $this->assertCount(2, $discounts);
        $this->assertSame($kept, $discounts[0]);
        $this->assertSame(1, Discount::withTrashed()->where('coupon_id', Discount::query()->find($kept)->coupon_id)->count(), 'HALF was not redeemed again');
        // 1000 at 50% off, then 100 off: 400.
        $this->assertSame(400, $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $this->apiHeaders())->json('total'));
    }

    public function test_only_the_items_own_discounts_can_be_kept(): void
    {
        $subscription = $this->subscription();
        $other = $this->subscription();
        $item = $subscription->items()->sole();
        $foreign = Discount::query()->where('subscription_item_id', $other->items()->sole()->id)->sole()->id;

        $this->update($subscription, ['items' => [['id' => $item->id, 'discounts' => [['discount' => $foreign]]]]])
            ->assertStatus(400)->assertJsonPath('error.param', 'items');
        $this->assertSame(1, Discount::query()->where('subscription_item_id', $item->id)->count(), 'nothing ended');

        $price = $this->makePrice()->id;
        $this->postJson('/v1/subscriptions', ['customer' => $this->makeCustomer()->id, 'items' => [['price' => $price, 'discounts' => [['discount' => $foreign]]]]], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'items');
        $this->postJson('/v1/subscriptions', ['customer' => $this->makeCustomer()->id, 'items' => [['price' => $price]], 'discounts' => [['discount' => $foreign]]], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'discounts');
        $this->assertSame(2, Subscription::query()->count());
    }

    public function test_a_pending_update_keeps_the_item_discount_when_it_is_applied(): void
    {
        $subscription = $this->subscription(3000, ['collection_method' => 'charge_automatically']);
        app(InvoiceService::class)->recordPayment(Invoice::query()->findOrFail($subscription->latest_invoice_id), ['reference' => 'first']);
        $item = $subscription->items()->sole();
        $kept = Discount::query()->where('subscription_item_id', $item->id)->sole()->id;
        $this->travelTo('2026-11-16 00:00:00');

        $invoice = $this->update($subscription, [
            'items' => [['id' => $item->id, 'quantity' => 2, 'discounts' => [['discount' => $kept]]]],
            'payment_behavior' => 'pending_if_incomplete',
        ])->assertOk()->assertJsonPath('items.data.0.quantity', 1)->json('latest_invoice');

        app(InvoiceService::class)->recordPayment(Invoice::query()->findOrFail($invoice), ['reference' => 'upgrade']);

        $this->assertSame(2, $item->refresh()->quantity);
        $this->assertSame([$kept], Discount::query()->where('subscription_item_id', $item->id)->pluck('id')->all());
        // 2 x 3000 at 50% off.
        $this->assertSame(3000, $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $this->apiHeaders())->json('total'));
    }
}
