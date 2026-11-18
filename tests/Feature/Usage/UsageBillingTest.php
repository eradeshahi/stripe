<?php

namespace Tests\Feature\Usage;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\UsageAggregator;
use App\Models\BillingMeter;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\MeterEvent;
use App\Models\MeterEventError;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class UsageBillingTest extends TestCase
{
    private function meter(string $formula = 'sum', array $extra = []): BillingMeter
    {
        return BillingMeter::create($extra + ['display_name' => 'API calls', 'event_name' => 'api_calls_'.$formula, 'aggregation' => $formula]);
    }

    /** @return array<string, mixed> */
    private function send(BillingMeter $meter, Customer $customer, string|int|null $value, array $extra = []): array
    {
        return $this->postJson('/v1/billing/meter_events', $extra + [
            'event_name' => $meter->event_name,
            'payload' => ['stripe_customer_id' => $customer->id, 'value' => $value],
        ], $this->apiHeaders())->assertOk()->json();
    }

    private function meteredItem(BillingMeter $meter, ?Customer $customer = null): SubscriptionItem
    {
        $price = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id]);
        $subscription = $this->makeSubscription($customer, [['price' => $price->id]]);

        return $subscription->items()->first();
    }

    private function quantity(SubscriptionItem $item): int
    {
        return app(UsageAggregator::class)->quantityFor(
            $item->fresh(),
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );
    }

    public function test_meter_lifecycle_emits_events_and_enforces_immutability(): void
    {
        $headers = $this->apiHeaders();

        $id = $this->postJson('/v1/billing/meters', [
            'display_name' => 'API calls',
            'event_name' => 'api_calls',
            'default_aggregation' => ['formula' => 'sum'],
        ], $headers)->assertOk()
            ->assertJsonPath('object', 'billing.meter')
            ->assertJsonPath('customer_mapping.event_payload_key', 'stripe_customer_id')
            ->assertJsonPath('value_settings.event_payload_key', 'value')
            ->json('id');

        $this->assertStringStartsWith('mtr_', $id);

        $this->postJson('/v1/billing/meters', [
            'display_name' => 'Dup', 'event_name' => 'api_calls', 'default_aggregation' => ['formula' => 'count'],
        ], $headers)->assertStatus(400)->assertJsonPath('error.code', 'resource_already_exists');

        $this->postJson("/v1/billing/meters/{$id}", ['display_name' => 'Renamed'], $headers)->assertOk()->assertJsonPath('display_name', 'Renamed');
        $this->postJson("/v1/billing/meters/{$id}", ['event_name' => 'x'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $this->postJson("/v1/billing/meters/{$id}/deactivate", [], $headers)->assertOk()->assertJsonPath('status', 'inactive');
        $this->postJson("/v1/billing/meters/{$id}/deactivate", [], $headers)->assertOk();
        $this->getJson('/v1/billing/meters?status=active', $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/v1/billing/meters/{$id}/reactivate", [], $headers)->assertOk()->assertJsonPath('status', 'active');

        $this->assertSame(
            ['billing.meter.created', 'billing.meter.updated', 'billing.meter.deactivated', 'billing.meter.reactivated'],
            Event::query()->orderBy('id')->pluck('type')->all(),
        );

        $other = $this->createAccount();
        $this->getJson("/v1/billing/meters/{$id}", $this->apiHeaders(account: $other))->assertStatus(404);
        $this->postJson('/v1/billing/meters', [
            'display_name' => 'API calls', 'event_name' => 'api_calls', 'default_aggregation' => ['formula' => 'sum'],
        ], $this->apiHeaders(livemode: true))->assertOk();
    }

    public function test_pause_set_during_the_deferred_renewal_window_keeps_the_draft(): void
    {
        $subscription = $this->meteredItem($this->meter())->subscription;

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $draft = Invoice::query()->where('subscription_id', $subscription->id)->where('status', InvoiceStatus::Draft)->sole();
        $this->assertNotNull($draft->automatically_finalizes_at);

        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ['behavior' => 'keep_as_draft']], $this->apiHeaders())->assertOk();
        $this->travel(2)->hours();
        app(BillingEngine::class)->run();

        $this->assertSame(InvoiceStatus::Draft, $draft->fresh()->status);
    }

    public function test_deferred_renewal_of_an_unpaid_subscription_is_held_as_a_draft(): void
    {
        $subscription = $this->meteredItem($this->meter())->subscription;

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $draft = Invoice::query()->where('subscription_id', $subscription->id)->where('status', InvoiceStatus::Draft)->sole();
        $subscription->fresh()->update(['status' => SubscriptionStatus::Unpaid]);
        $this->travel(2)->hours();
        app(BillingEngine::class)->run();

        $draft->refresh();
        $this->assertSame(InvoiceStatus::Draft, $draft->status);
        $this->assertFalse((bool) $draft->auto_advance);
    }

    public function test_renewal_usage_line_records_its_origin_and_the_invoice_its_calculation_version(): void
    {
        $meter = $this->meter();
        $item = $this->meteredItem($meter);
        $subscription = $item->subscription;
        $this->send($meter, $subscription->customer, 4, ['identifier' => 'a']);
        $this->send($meter, $subscription->customer, 3, ['identifier' => 'b']);
        $this->send($meter, $subscription->customer, 9, ['identifier' => 'c']);
        $this->postJson('/v1/billing/meter_event_adjustments', [
            'event_name' => $meter->event_name, 'type' => 'cancel', 'cancel' => ['identifier' => 'c'],
        ], $this->apiHeaders())->assertOk();

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $this->travel(2)->hours();
        app(BillingEngine::class)->run();

        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->where('status', InvoiceStatus::Open)->sole();
        $json = $this->getJson("/v1/invoices/{$invoice->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('calculation_version', 1)
            ->json();
        $line = collect($json['lines']['data'])->firstWhere('subscription_item', $item->id);

        $this->assertSame(7, $line['quantity']);
        $this->assertSame([
            'source' => 'meter', 'meter' => $meter->id, 'aggregation' => 'sum',
            'start' => $subscription->current_period_start->getTimestamp(), 'end' => $subscription->current_period_end->getTimestamp(),
            'events' => 2, 'value' => '7.00000000', 'quantity' => 7, 'billed_on_item' => null,
        ], collect($line['usage'])->except('computed_at')->all());
        $this->assertGreaterThanOrEqual($subscription->current_period_end->getTimestamp(), $line['usage']['computed_at']);
    }

    public function test_identifier_dedupes_and_timestamp_window_is_enforced(): void
    {
        $meter = $this->meter();
        $customer = $this->makeCustomer();

        $first = $this->send($meter, $customer, 5, ['identifier' => 'evt-1']);
        $second = $this->send($meter, $customer, 7, ['identifier' => 'evt-1']);

        $this->assertEquals($first, $second); // MySQL JSON columns may reorder payload keys
        $this->assertSame(1, MeterEvent::query()->count());

        $headers = $this->apiHeaders();
        $body = fn (int $timestamp) => [
            'event_name' => $meter->event_name,
            'payload' => ['stripe_customer_id' => $customer->id, 'value' => '1'],
            'timestamp' => $timestamp,
        ];

        $this->postJson('/v1/billing/meter_events', $body(now()->subDays(36)->getTimestamp()), $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'timestamp_too_far_in_past');
        $this->postJson('/v1/billing/meter_events', $body(now()->addMinutes(6)->getTimestamp()), $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'timestamp_in_future');
        $this->postJson('/v1/billing/meter_events', $body(now()->subDays(34)->getTimestamp()), $headers)->assertOk();
    }

    public function test_rejections_cover_customer_value_and_inactive_meter(): void
    {
        $meter = $this->meter();
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();
        $post = fn (array $payload, ?string $name = null) => $this->postJson('/v1/billing/meter_events', [
            'event_name' => $name ?? $meter->event_name, 'payload' => $payload,
        ], $headers);

        $post(['stripe_customer_id' => 'cus_nope', 'value' => '1'])->assertStatus(400)->assertJsonPath('error.code', 'meter_event_customer_not_found');
        $post(['stripe_customer_id' => $customer->id])->assertStatus(400)->assertJsonPath('error.code', 'meter_event_value_not_found');
        $post(['stripe_customer_id' => $customer->id, 'value' => 'abc'])->assertStatus(400)->assertJsonPath('error.code', 'meter_event_invalid_value');
        $post(['value' => '1'], 'unknown')->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');

        $meter->update(['status' => 'inactive']);
        $post(['stripe_customer_id' => $customer->id, 'value' => '1'])->assertStatus(400)->assertJsonPath('error.code', 'archived_meter');

        $this->assertSame(5, MeterEventError::query()->count());
    }

    public function test_aggregation_formulas_and_negative_total_clamp(): void
    {
        $customer = $this->makeCustomer();

        $sum = $this->meter('sum');
        $item = $this->meteredItem($sum, $customer);
        $this->send($sum, $customer, 10);
        $this->send($sum, $customer, '2.5');
        $this->assertSame(13, $this->quantity($item));
        $this->send($sum, $customer, -20);
        $this->assertSame(0, $this->quantity($item));

        $last = $this->meter('last');
        $lastItem = $this->meteredItem($last, $this->makeCustomer(['email' => 'b@example.com']));
        foreach ([3, 9, 4] as $i => $value) {
            $this->send($last, $lastItem->subscription->customer, $value, ['timestamp' => now()->subMinutes(10 - $i)->getTimestamp()]);
        }
        $this->assertSame(4, $this->quantity($lastItem));

        $count = $this->meter('count');
        $countItem = $this->meteredItem($count, $customer);
        foreach (range(1, 3) as $i) {
            $this->send($count, $customer, null, ['payload' => ['stripe_customer_id' => $customer->id]]);
        }
        $this->assertSame(3, $this->quantity($countItem));
    }

    public function test_cancelled_events_leave_aggregation_and_summaries_list_newest_window_first(): void
    {
        $meter = $this->meter();
        $customer = $this->makeCustomer();
        $headers = $this->apiHeaders();
        $hour = now()->toImmutable()->startOfHour();

        $this->send($meter, $customer, 4, ['identifier' => 'a', 'timestamp' => $hour->subHours(2)->addMinutes(5)->getTimestamp()]);
        $this->send($meter, $customer, 6, ['identifier' => 'b', 'timestamp' => $hour->subHours(2)->addMinutes(10)->getTimestamp()]);
        $this->send($meter, $customer, 1, ['identifier' => 'c', 'timestamp' => $hour->subMinutes(1)->getTimestamp()]);

        $query = http_build_query([
            'customer' => $customer->id,
            'start_time' => $hour->subHours(2)->getTimestamp(),
            'end_time' => $hour->getTimestamp(),
            'value_grouping_window' => 'hour',
        ]);

        $page = $this->getJson("/v1/billing/meters/{$meter->id}/event_summaries?{$query}&limit=1", $headers)->assertOk()
            ->assertJsonPath('has_more', true)
            ->assertJsonPath('data.0.aggregated_value', 1)
            ->assertJsonPath('data.0.start_time', $hour->subHour()->getTimestamp());

        $next = $this->getJson("/v1/billing/meters/{$meter->id}/event_summaries?{$query}&starting_after=".$page->json('data.0.id'), $headers)->assertOk()
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('data.0.aggregated_value', 10);

        $this->getJson("/v1/billing/meters/{$meter->id}/event_summaries?{$query}&ending_before=".$next->json('data.0.id'), $headers)->assertOk()
            ->assertJsonPath('data.0.aggregated_value', 1);

        $this->postJson('/v1/billing/meter_event_adjustments', [
            'event_name' => $meter->event_name, 'type' => 'cancel', 'cancel' => ['identifier' => 'b'],
        ], $headers)->assertOk()->assertJsonPath('status', 'complete');

        $this->getJson("/v1/billing/meters/{$meter->id}/event_summaries?{$query}&starting_after=".$page->json('data.0.id'), $headers)
            ->assertJsonPath('data.0.aggregated_value', 4);

        $this->getJson("/v1/billing/meters/{$meter->id}/event_summaries?customer={$customer->id}&start_time=61&end_time=120", $headers)
            ->assertStatus(400);
    }

    public function test_pre_aggregated_meter_keeps_latest_event_per_window(): void
    {
        $meter = $this->meter('sum', ['event_name' => 'seats', 'event_time_window' => 'hour']);
        $customer = $this->makeCustomer();

        $this->send($meter, $customer, 5);
        $this->send($meter, $customer, 8);

        $this->assertSame(
            '8.00000000',
            app(UsageAggregator::class)->aggregate($meter, $customer->id, now()->subDay()->toImmutable(), now()->addDay()->toImmutable()),
        );
    }

    public function test_only_the_earliest_item_of_a_customer_bills_a_shared_meter(): void
    {
        $meter = $this->meter();
        $customer = $this->makeCustomer();
        $first = $this->meteredItem($meter, $customer);
        $second = $this->meteredItem($meter, $customer);
        $other = $this->meteredItem($meter);
        $first->forceFill(['created_at' => now()->subHour()])->save();
        $this->send($meter, $customer, 5);
        $this->send($meter, $other->subscription->customer, 3);

        $this->assertSame(5, $this->quantity($first));
        $this->assertSame(0, $this->quantity($second));
        $this->assertSame(3, $this->quantity($other));
    }

    public function test_legacy_usage_records_still_bill_and_meter_items_reject_them(): void
    {
        $price = $this->makePrice(['usage_type' => 'metered']);
        $item = $this->makeSubscription(null, [['price' => $price->id]])->items()->first();
        $headers = $this->apiHeaders();

        $this->postJson("/v1/subscription_items/{$item->id}/usage_records", ['quantity' => 5], $headers)
            ->assertOk()->assertJsonPath('object', 'usage_record');
        $this->postJson("/v1/subscription_items/{$item->id}/usage_records", ['quantity' => 2, 'action' => 'increment'], $headers)->assertOk();

        $this->assertSame(7, $this->quantity($item));

        $meterItem = $this->meteredItem($this->meter());
        $this->postJson("/v1/subscription_items/{$meterItem->id}/usage_records", ['quantity' => 1], $headers)->assertStatus(400);
    }
}
