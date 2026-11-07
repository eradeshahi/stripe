<?php

namespace Tests\Feature\Usage;

use App\Billing\Services\BillingEngine;
use App\Models\BillingMeter;
use App\Models\InvoiceLineItem;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** recurring.aggregate_usage on legacy metered prices (usage records, no meter), billed as Stripe defines each mode. */
class AggregateUsageTest extends TestCase
{
    private const MODES = ['sum', 'max', 'last_during_period', 'last_ever'];

    public function test_the_price_api_accepts_aggregate_usage_only_on_legacy_metered_prices(): void
    {
        $product = $this->makeProduct()->id;
        $price = fn (array $recurring) => $this->postJson('/v1/prices', ['currency' => 'usd', 'unit_amount' => 10, 'product' => $product, 'recurring' => ['interval' => 'month'] + $recurring], $this->apiHeaders());

        $price(['usage_type' => 'metered', 'aggregate_usage' => 'max'])->assertOk()->assertJsonPath('recurring.aggregate_usage', 'max');
        $price(['usage_type' => 'metered'])->assertOk()->assertJsonPath('recurring.aggregate_usage', 'sum');
        $price([])->assertOk()->assertJsonPath('recurring.aggregate_usage', null);
        $price(['aggregate_usage' => 'max'])->assertStatus(400)->assertJsonPath('error.param', 'recurring[aggregate_usage]');
        $price(['usage_type' => 'metered', 'aggregate_usage' => 'average'])->assertStatus(400);

        $meter = BillingMeter::create(['display_name' => 'Calls', 'event_name' => 'calls', 'aggregation' => 'sum']);
        $price(['usage_type' => 'metered', 'meter' => $meter->id, 'aggregate_usage' => 'max'])->assertStatus(400)->assertJsonPath('error.param', 'recurring[aggregate_usage]');
        $price(['usage_type' => 'metered', 'meter' => $meter->id])->assertOk()->assertJsonPath('recurring.aggregate_usage', null);
    }

    public function test_each_mode_bills_its_own_quantity_in_summaries_previews_and_renewals(): void
    {
        $start = CarbonImmutable::parse('2027-01-01 00:00:00');
        $this->travelTo($start);
        $items = array_map(fn (string $mode) => ['price' => $this->makePrice(['usage_type' => 'metered', 'unit_amount' => 10, 'aggregate_usage' => $mode])->id], self::MODES);
        $subscription = $this->makeSubscription(null, $items);
        $byMode = $subscription->items->mapWithKeys(fn ($item) => [$item->price->aggregate_usage => $item->id]);
        $headers = $this->apiHeaders();
        $this->travelTo($start->addDays(4));

        // Jan 2: 5 + 3 = 8; Jan 3: set to 2; Jan 4: 6.
        foreach ($byMode as $item) {
            foreach ([[5, 'increment', 1], [3, 'increment', 1], [2, 'set', 2], [6, 'increment', 3]] as [$quantity, $action, $day]) {
                $this->postJson("/v1/subscription_items/{$item}/usage_records", ['quantity' => $quantity, 'action' => $action, 'timestamp' => $start->addDays($day)->getTimestamp()], $headers)->assertOk();
            }
        }

        $usage = fn (string $mode) => $this->getJson("/v1/subscription_items/{$byMode[$mode]}/usage_record_summaries", $headers)->json('data.0.total_usage');
        $this->assertSame([16, 8, 6, 6], array_map($usage, self::MODES));

        $preview = $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $headers)->assertOk()->json();
        $this->assertSame(360, $preview['total']); // 10 x (16 + 8 + 6 + 6)

        $this->travelTo($start->addMonth()->addHour()->addMinute());
        app(BillingEngine::class)->run();

        $billed = InvoiceLineItem::query()->whereIn('subscription_item_id', $byMode->all())->pluck('quantity', 'subscription_item_id');
        $this->assertSame([16, 8, 6, 6], array_map(fn (string $mode) => (int) $billed[$byMode[$mode]], self::MODES));

        // February has no records: only last_ever carries the January value over.
        $this->assertSame([0, 0, 0, 6], array_map($usage, self::MODES));
        $this->assertSame(60, $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $headers)->json('total'));
    }
}
