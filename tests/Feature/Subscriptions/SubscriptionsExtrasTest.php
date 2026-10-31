<?php

namespace Tests\Feature\Subscriptions;

use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Models\Event;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SubscriptionsExtrasTest extends TestCase
{
    private function create(array $extra = []): TestResponse
    {
        return $this->postJson('/v1/subscriptions', $extra + [
            'customer' => $this->makeCustomer()->id,
            'items' => [['price' => $this->makePrice(['unit_amount' => 3000])->id, 'quantity' => 1]],
            'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders());
    }

    private function ts(string $date): int
    {
        return CarbonImmutable::parse($date)->getTimestamp();
    }

    public function test_anchor_config_on_the_31st_bills_a_stub_in_february_and_keeps_the_day_afterwards(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-10 00:00:00'));

        $response = $this->create(['billing_cycle_anchor_config' => ['day_of_month' => 31, 'hour' => 12]])->assertOk()
            ->assertJsonPath('billing_cycle_anchor', $this->ts('2027-02-28 12:00:00'))
            ->assertJsonPath('current_period_start', $this->ts('2027-02-10 00:00:00'))
            ->assertJsonPath('current_period_end', $this->ts('2027-02-28 12:00:00'))
            ->assertJsonPath('billing_cycle_anchor_config.day_of_month', 31);

        $subscription = Subscription::query()->findOrFail($response->json('id'));
        $this->assertLessThan(3000, $subscription->latestInvoice->total);
        app(InvoiceService::class)->markPaid($subscription->latestInvoice, outOfBand: true);

        $this->travelTo(CarbonImmutable::parse('2027-02-28 12:30:00'));
        app(BillingEngine::class)->run();

        $this->assertSame($this->ts('2027-03-31 12:00:00'), $subscription->refresh()->current_period_end->getTimestamp());
    }

    public function test_anchor_config_conflicts_are_rejected(): void
    {
        $this->create(['billing_cycle_anchor_config' => ['day_of_month' => 5], 'billing_cycle_anchor' => now()->addDays(3)->timestamp])->assertStatus(400);
        $this->create(['billing_cycle_anchor_config' => ['day_of_month' => 5], 'backdate_start_date' => now()->subDays(3)->timestamp])->assertStatus(400);
        $this->create(['billing_cycle_anchor_config' => ['day_of_month' => 5, 'month' => 3]])->assertStatus(400);
        $this->create(['billing_cycle_anchor_config' => ['day_of_month' => 32]])->assertStatus(400);
    }

    public function test_pause_then_resume(): void
    {
        $id = $this->create()->assertOk()->assertJsonPath('status', 'active')->json('id');

        $this->postJson("/v1/subscriptions/{$id}/pause", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'paused');
        $this->assertContains('customer.subscription.paused', Event::query()->pluck('type')->all());

        $this->postJson("/v1/subscriptions/{$id}/pause", [], $this->apiHeaders())->assertStatus(409);

        $this->postJson("/v1/subscriptions/{$id}/resume", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'active');
        $this->assertContains('customer.subscription.resumed', Event::query()->pluck('type')->all());
    }

    public function test_search_by_status_customer_and_metadata(): void
    {
        $customer = $this->makeCustomer();
        $active = $this->create(['customer' => $customer->id, 'metadata' => ['plan' => 'gold']])->json('id');
        $paused = $this->create()->json('id');
        $this->postJson("/v1/subscriptions/{$paused}/pause", [], $this->apiHeaders());

        $ids = fn (string $query) => collect($this->getJson('/v1/subscriptions/search?'.http_build_query(['query' => $query]), $this->apiHeaders())
            ->assertOk()->assertJsonPath('object', 'search_result')->json('data'))->pluck('id')->all();

        $this->assertSame([$paused], $ids("status:'paused'"));
        $this->assertSame([$active], $ids("customer:'{$customer->id}' AND metadata['plan']:'gold'"));
        $this->assertSame([$active], $ids("-status:'paused' AND created>1"));

        $this->getJson('/v1/subscriptions/search?query='.urlencode("status:'bogus'"), $this->apiHeaders())->assertStatus(400);
        $this->getJson('/v1/subscriptions/search?query='.urlencode("nope:'x'"), $this->apiHeaders())->assertStatus(400);
    }
}
