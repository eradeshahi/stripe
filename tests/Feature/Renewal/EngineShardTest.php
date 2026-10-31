<?php

namespace Tests\Feature\Renewal;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class EngineShardTest extends TestCase
{
    private function dueSubscriptions(int $count): array
    {
        $start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($start);
        $price = $this->makePrice();
        $ids = [];

        foreach (range(1, $count) as $i) {
            $subscription = Subscription::create([
                'customer_id' => $this->makeCustomer(['email' => "c{$i}@example.com"])->id,
                'status' => SubscriptionStatus::Active,
                'collection_method' => 'charge_automatically',
                'currency' => 'usd',
                'billing_cycle_anchor' => $start,
                'current_period_start' => $start,
                'current_period_end' => $start->addMonth(),
            ]);
            SubscriptionItem::create(['subscription_id' => $subscription->id, 'price_id' => $price->id, 'quantity' => 1]);
            $ids[] = $subscription->id;
        }

        $this->travelTo($start->addMonth()->addMinute());

        return $ids;
    }

    private function rolled(array $ids): array
    {
        return array_values(array_filter($ids, fn (string $id) => Subscription::find($id)->current_period_end->greaterThan(now())));
    }

    public function test_shards_split_a_pass_without_overlap_or_gaps(): void
    {
        $ids = $this->dueSubscriptions(8);
        $inShard0 = array_values(array_filter($ids, fn (string $id) => crc32($id) % 2 === 0));

        app(BillingEngine::class)->run([0, 2]);

        $this->assertEqualsCanonicalizing($inShard0, $this->rolled($ids));

        app(BillingEngine::class)->run([1, 2]);

        $this->assertEqualsCanonicalizing($ids, $this->rolled($ids));
    }

    public function test_the_advance_command_rejects_a_malformed_shard(): void
    {
        $this->artisan('billing:advance', ['--shard' => '2/2'])->assertFailed();
        $this->artisan('billing:advance', ['--shard' => 'x'])->assertFailed();
        $this->artisan('billing:advance', ['--shard' => '1/2'])->assertSuccessful();
    }
}
