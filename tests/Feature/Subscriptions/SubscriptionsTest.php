<?php

namespace Tests\Feature\Subscriptions;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\SubscriptionLifecycle;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SubscriptionsTest extends TestCase
{
    private function create(array $extra = [], ?Price $price = null, ?Customer $customer = null): TestResponse
    {
        return $this->postJson('/v1/subscriptions', $extra + [
            'customer' => ($customer ?? $this->makeCustomer())->id,
            'items' => [['price' => ($price ?? $this->makePrice(['unit_amount' => 3000]))->id, 'quantity' => 1]],
        ], $this->apiHeaders());
    }

    private function change(string $id, array $params): TestResponse
    {
        return $this->postJson("/v1/subscriptions/{$id}", $params, $this->apiHeaders());
    }

    private function events(): array
    {
        return Event::query()->orderBy('id')->pluck('type')->all();
    }

    private function pendingTotal(string $subscriptionId): int
    {
        return (int) InvoiceItem::query()->where('subscription_id', $subscriptionId)->whereNull('invoice_id')->sum('amount');
    }

    public function test_default_incomplete_waits_for_the_first_invoice_to_be_paid(): void
    {
        $id = $this->create()->assertOk()
            ->assertJsonPath('object', 'subscription')
            ->assertJsonPath('status', 'incomplete')
            ->assertJsonPath('items.data.0.quantity', 1)
            ->json('id');

        $subscription = Subscription::query()->findOrFail($id);
        $invoice = Invoice::query()->where('subscription_id', $id)->firstOrFail();

        $this->assertSame(3000, $invoice->amount_due);
        $this->assertNotNull($subscription->incomplete_expires_at);
        $this->assertSame(
            ['customer.subscription.created', 'invoice.created', 'invoice.finalized', 'invoice.payment_requested'],
            array_values(array_filter($this->events(), fn ($t) => $t !== 'customer.created')),
        );

        $request = Event::query()->where('type', 'invoice.payment_requested')->firstOrFail()->data['payment_request'];
        $this->assertSame([1, 'incomplete'], [$request['attempt'], $request['phase']]);
        $this->assertNotNull($invoice->refresh()->grace_ends_at);

        app(BillingEngine::class)->run();
        $this->assertSame(1, Event::query()->where('type', 'invoice.payment_requested')->count());

        $this->change($id, ['items' => [['price' => $this->makePrice()->id]]])
            ->assertStatus(400)->assertJsonPath('error.code', 'subscription_incomplete');

        app(InvoiceService::class)->recordPayment($invoice, ['reference' => 'ref_1']);

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_voiding_the_first_invoice_does_not_activate_an_incomplete_subscription(): void
    {
        $id = $this->create()->assertOk()->json('id');
        $invoice = Subscription::query()->findOrFail($id)->latest_invoice_id;

        $this->postJson("/v1/invoices/{$invoice}/void", [], $this->apiHeaders())->assertOk();

        $this->assertSame(SubscriptionStatus::Incomplete, Subscription::query()->findOrFail($id)->status);
    }

    public function test_allow_incomplete_and_send_invoice_are_active_at_once(): void
    {
        $this->create(['payment_behavior' => 'allow_incomplete'])->assertOk()->assertJsonPath('status', 'active');

        $this->create(['collection_method' => 'send_invoice'])
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_missing');
        $this->create(['collection_method' => 'send_invoice', 'days_until_due' => 14])
            ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('days_until_due', 14);

        $this->create(['payment_behavior' => 'error_if_incomplete'])
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported');
    }

    public function test_coupon_and_promotion_code_are_redeemed_through_discounts(): void
    {
        $headers = $this->apiHeaders();
        $this->postJson('/v1/coupons', ['id' => 'TEN', 'percent_off' => 10, 'duration' => 'forever'], $headers)->assertOk();
        $coupon = $this->postJson('/v1/coupons', ['id' => 'FIVE', 'percent_off' => 5, 'duration' => 'forever'], $headers)->json('id');
        $promo = $this->postJson('/v1/promotion_codes', ['coupon' => $coupon, 'code' => 'SAVE5'], $headers)->assertOk()->json('id');

        $id = $this->create(['coupon' => 'TEN', 'payment_behavior' => 'allow_incomplete'])->assertOk()
            ->assertJsonPath('discount.coupon.id', 'TEN')->json('id');
        $this->assertSame(2700, Invoice::query()->where('subscription_id', $id)->value('total'));

        $this->change($id, ['promotion_code' => $promo])->assertOk()
            ->assertJsonPath('discount.coupon.id', 'FIVE')->assertJsonPath('discount.promotion_code', $promo);

        $item = $this->create(['payment_behavior' => 'allow_incomplete', 'items' => [['price' => $this->makePrice(['unit_amount' => 3000])->id, 'discounts' => [['coupon' => 'TEN']]]]])
            ->assertOk()->assertJsonCount(1, 'items.data.0.discounts')->assertJsonPath('discount', null);
        $this->assertSame(2700, Invoice::query()->where('subscription_id', $item->json('id'))->value('total'));

        $this->create(['coupon' => 'NOPE'])->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
        $this->create(['coupon' => 'TEN', 'promotion_code' => $promo])->assertStatus(400);
    }

    public function test_quantity_change_prorates_per_second_and_always_invoice_bills_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:00:00'));
        $id = $this->create(['collection_method' => 'send_invoice', 'days_until_due' => 7])->json('id');
        $itemId = Subscription::query()->findOrFail($id)->items()->value('id');

        $this->travelTo(CarbonImmutable::parse('2026-11-16 00:00:00'));

        $this->change($id, ['items' => [['id' => $itemId, 'quantity' => 3]]])->assertOk()->assertJsonPath('items.data.0.quantity', 3);
        $this->assertSame([-1500, 4500], InvoiceItem::query()->where('subscription_id', $id)->orderBy('amount')->pluck('amount')->all());

        $this->change($id, ['items' => [['id' => $itemId, 'quantity' => 1]], 'proration_behavior' => 'none'])->assertOk();
        $this->assertSame(3000, $this->pendingTotal($id));

        $this->change($id, ['items' => [['id' => $itemId, 'quantity' => 2]], 'proration_behavior' => 'always_invoice'])->assertOk();

        $invoice = Invoice::query()->findOrFail(Subscription::query()->findOrFail($id)->latest_invoice_id);
        $this->assertSame(4500, $invoice->total);
        $this->assertSame(0, $this->pendingTotal($id));
        $this->assertContains('customer.subscription.updated', $this->events());
    }

    public function test_billing_cycle_anchor_now_resets_the_period_and_invoices_immediately(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:00:00'));
        $id = $this->create(['payment_behavior' => 'allow_incomplete', 'collection_method' => 'send_invoice', 'days_until_due' => 7])->json('id');

        $this->travelTo(CarbonImmutable::parse('2026-11-16 00:00:00'));
        $response = $this->change($id, ['billing_cycle_anchor' => 'now'])->assertOk();

        $this->assertSame(CarbonImmutable::parse('2026-11-16 00:00:00')->getTimestamp(), $response->json('billing_cycle_anchor'));
        $this->assertSame(CarbonImmutable::parse('2026-12-16 00:00:00')->getTimestamp(), $response->json('current_period_end'));

        $invoice = Invoice::query()->findOrFail($response->json('latest_invoice'));
        $this->assertSame('subscription_update', $invoice->billing_reason->value);
        $this->assertSame(3000 - 1500, $invoice->total);
    }

    public function test_future_anchor_bills_a_prorated_stub_and_backdating_bills_elapsed_periods(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:00:00'));
        $anchor = CarbonImmutable::parse('2026-11-16 00:00:00')->getTimestamp();

        $stub = $this->create(['billing_cycle_anchor' => $anchor, 'collection_method' => 'send_invoice', 'days_until_due' => 7])
            ->assertOk()->assertJsonPath('current_period_end', $anchor)->assertJsonPath('billing_cycle_anchor', $anchor);
        $this->assertSame(1452, Invoice::query()->findOrFail($stub->json('latest_invoice'))->total);

        $free = $this->create(['billing_cycle_anchor' => $anchor, 'proration_behavior' => 'none'])
            ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('latest_invoice', null);
        $this->assertSame(0, Invoice::query()->where('subscription_id', $free->json('id'))->count());

        $this->travelTo(CarbonImmutable::parse('2026-11-16 00:00:00'));
        $backdated = $this->create(['backdate_start_date' => CarbonImmutable::parse('2026-10-01 00:00:00')->getTimestamp(), 'collection_method' => 'send_invoice', 'days_until_due' => 7])
            ->assertOk()->assertJsonPath('current_period_start', CarbonImmutable::parse('2026-11-01 00:00:00')->getTimestamp());
        $this->assertSame(6000, Invoice::query()->findOrFail($backdated->json('latest_invoice'))->total);

        $this->create(['backdate_start_date' => now()->addDay()->timestamp])->assertStatus(400);
    }

    public function test_cancellation_flags_are_exclusive_and_reversible(): void
    {
        $id = $this->create(['payment_behavior' => 'allow_incomplete'])->json('id');
        $end = Subscription::query()->findOrFail($id)->current_period_end->getTimestamp();

        $this->change($id, ['cancel_at_period_end' => 'true'])->assertOk()
            ->assertJsonPath('cancel_at_period_end', true)->assertJsonPath('cancel_at', $end)
            ->assertJsonPath('cancellation_details.reason', 'cancellation_requested');

        $this->change($id, ['cancel_at_period_end' => 'true', 'cancel_at' => $end + 100])->assertStatus(400);

        $this->change($id, ['cancel_at' => $end + 100])->assertOk()
            ->assertJsonPath('cancel_at', $end + 100)->assertJsonPath('cancel_at_period_end', false);

        $this->change($id, ['cancel_at' => ''])->assertOk()
            ->assertJsonPath('cancel_at', null)->assertJsonPath('canceled_at', null);

        $this->change($id, ['cancel_at' => now()->subDay()->timestamp])->assertStatus(400);
    }

    public function test_delete_cancels_with_a_final_prorated_invoice_when_asked(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:00:00'));
        $id = $this->create(['collection_method' => 'send_invoice', 'days_until_due' => 7])->json('id');
        $this->travelTo(CarbonImmutable::parse('2026-11-16 00:00:00'));

        $this->deleteJson("/v1/subscriptions/{$id}", ['invoice_now' => 'true', 'prorate' => 'true', 'cancellation_details' => ['comment' => 'too pricey', 'feedback' => 'too_expensive']], $this->apiHeaders())
            ->assertOk()
            ->assertJsonPath('status', 'canceled')
            ->assertJsonPath('cancellation_details.feedback', 'too_expensive');

        $subscription = Subscription::query()->findOrFail($id);
        $this->assertSame(-1500, Invoice::query()->findOrFail($subscription->latest_invoice_id)->total);
        $this->assertNotNull($subscription->ended_at);
        $this->assertContains('customer.subscription.deleted', $this->events());

        $this->change($id, ['metadata' => ['a' => 'b']])->assertStatus(400)->assertJsonPath('error.code', 'subscription_ended');
    }

    public function test_pause_collection_is_stored_and_resume_reactivates_a_paused_subscription(): void
    {
        $this->freezeTime();

        $id = $this->create(['payment_behavior' => 'allow_incomplete'])->json('id');
        $resumesAt = now()->addDays(10)->timestamp;

        $this->change($id, ['pause_collection' => ['behavior' => 'void', 'resumes_at' => $resumesAt]])->assertOk()
            ->assertJsonPath('pause_collection.behavior', 'void')->assertJsonPath('pause_collection.resumes_at', $resumesAt);

        $subscription = Subscription::query()->findOrFail($id);
        $this->assertTrue($subscription->isCollectionPaused());

        $this->change($id, ['pause_collection' => ''])->assertOk()->assertJsonPath('pause_collection', null);
        $this->postJson("/v1/subscriptions/{$id}/resume", [], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'subscription_not_paused');

        app(SubscriptionLifecycle::class)->transition($subscription, SubscriptionStatus::Paused);
        $this->postJson("/v1/subscriptions/{$id}/resume", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'active');

        $this->assertContains('customer.subscription.resumed', $this->events());
        $this->assertSame(2, Invoice::query()->where('subscription_id', $id)->count());
    }

    public function test_trial_can_be_ended_immediately_and_missing_payment_method_behavior_is_stored(): void
    {
        $this->freezeTime();

        $id = $this->create([
            'trial_period_days' => 14,
            'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']],
        ])->assertOk()->assertJsonPath('status', 'trialing')
            ->assertJsonPath('trial_settings.end_behavior.missing_payment_method', 'cancel')->json('id');

        $this->assertSame('cancel', Subscription::query()->findOrFail($id)->missingPaymentMethodBehavior());
        $this->assertSame(0, Invoice::query()->where('subscription_id', $id)->value('total'));

        $this->change($id, ['trial_end' => 'now', 'collection_method' => 'send_invoice', 'days_until_due' => 3])
            ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('trial_end', now()->timestamp);

        $this->assertSame(3000, Invoice::query()->where('subscription_id', $id)->latest('id')->value('total'));
        $this->change($id, ['trial_end' => 'now'])->assertStatus(400);
    }

    public function test_items_endpoints_add_change_and_remove_with_prorations(): void
    {
        $headers = $this->apiHeaders();
        $id = $this->create(['payment_behavior' => 'allow_incomplete'])->json('id');
        $first = Subscription::query()->findOrFail($id)->items()->value('id');
        $extra = $this->makePrice(['unit_amount' => 500]);

        $added = $this->postJson('/v1/subscription_items', ['subscription' => $id, 'price' => $extra->id, 'quantity' => 2], $headers)
            ->assertOk()->assertJsonPath('quantity', 2)->assertJsonPath('subscription', $id)->json('id');
        $this->assertGreaterThan(0, $this->pendingTotal($id));

        $this->postJson('/v1/subscription_items', ['subscription' => $id, 'price' => $extra->id], $headers)->assertStatus(400);
        $this->postJson("/v1/subscription_items/{$added}", ['quantity' => 5], $headers)->assertOk()->assertJsonPath('quantity', 5);
        $this->getJson("/v1/subscription_items?subscription={$id}", $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/v1/subscription_items', $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_missing');

        $this->deleteJson("/v1/subscription_items/{$added}", [], $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->deleteJson("/v1/subscription_items/{$first}", [], $headers)->assertStatus(400);
    }

    public function test_listing_filters_and_tenant_isolation(): void
    {
        $headers = $this->apiHeaders();
        $price = $this->makePrice();
        $customer = $this->makeCustomer();

        $live = $this->create(['payment_behavior' => 'allow_incomplete'], $price, $customer)->json('id');
        $ended = $this->create(['payment_behavior' => 'allow_incomplete'], $price, $customer)->json('id');
        $this->deleteJson("/v1/subscriptions/{$ended}", [], $headers)->assertOk();

        $this->getJson("/v1/subscriptions?customer={$customer->id}", $headers)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $live);
        $this->getJson("/v1/subscriptions?customer={$customer->id}&status=all", $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/v1/subscriptions?price={$price->id}&status=canceled", $headers)->assertOk()->assertJsonPath('data.0.id', $ended);
        $this->getJson('/v1/subscriptions?status=bogus', $headers)->assertStatus(400);
        $this->getJson("/v1/subscriptions/{$live}?expand[]=latest_invoice&expand[]=customer", $headers)
            ->assertOk()->assertJsonPath('latest_invoice.object', 'invoice')->assertJsonPath('customer.object', 'customer');

        $other = $this->createAccount('Other Co');
        $this->getJson("/v1/subscriptions/{$live}", $this->apiHeaders(account: $other))->assertStatus(404);
        $this->postJson('/v1/subscriptions', ['customer' => $customer->id, 'items' => [['price' => $price->id]]], $this->apiHeaders(account: $other))
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'customer');
        $this->getJson('/v1/subscriptions', $this->restrictedHeaders(['customers' => 'read']))->assertStatus(403);
    }
}
