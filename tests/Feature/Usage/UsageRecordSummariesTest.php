<?php

namespace Tests\Feature\Usage;

use App\Billing\Services\BillingEngine;
use Tests\TestCase;

class UsageRecordSummariesTest extends TestCase
{
    public function test_open_period_row_then_invoiced_periods_newest_first(): void
    {
        $price = $this->makePrice(['usage_type' => 'metered', 'unit_amount' => 10]);
        $item = $this->makeSubscription(null, [['price' => $price->id]])->items()->first();
        $headers = $this->apiHeaders();
        $url = "/v1/subscription_items/{$item->id}/usage_record_summaries";

        $this->postJson("/v1/subscription_items/{$item->id}/usage_records", ['quantity' => 4], $headers)->assertOk();

        $open = $this->getJson($url, $headers)->assertOk()
            ->assertJsonPath('object', 'list')
            ->assertJsonPath('data.0.object', 'usage_record_summary')
            ->assertJsonPath('data.0.invoice', null)
            ->assertJsonPath('data.0.period.end', null)
            ->assertJsonPath('data.0.total_usage', 4)
            ->json('data.0');
        $this->assertStringStartsWith('sis_', $open['id']);

        $this->travelTo(now()->addMonth()->addHour());
        app(BillingEngine::class)->run();

        $rows = $this->getJson($url, $headers)->assertOk()->json('data');
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]['invoice']);
        $this->assertSame(0, $rows[0]['total_usage']);
        $this->assertStringStartsWith('in_', $rows[1]['invoice']);
        $this->assertSame(4, $rows[1]['total_usage']);
        $this->assertNotNull($rows[1]['period']['end']);

        $this->getJson("{$url}?limit=1&starting_after={$rows[0]['id']}", $headers)->assertOk()
            ->assertJsonPath('data.0.id', $rows[1]['id'])->assertJsonPath('has_more', false);
        $this->getJson("{$url}?limit=1", $headers)->assertJsonPath('has_more', true);
        $this->getJson("{$url}?starting_after=sis_nope", $headers)->assertStatus(400);
    }

    public function test_licensed_items_and_other_accounts_are_rejected_and_scope_enforced(): void
    {
        $licensed = $this->makeSubscription()->items()->first();
        $headers = $this->apiHeaders();

        $this->getJson("/v1/subscription_items/{$licensed->id}/usage_record_summaries", $headers)->assertStatus(400);
        $this->getJson("/v1/subscription_items/{$licensed->id}/usage_record_summaries", $this->apiHeaders(account: $this->createAccount('Rival')))->assertStatus(404);
        $this->getJson("/v1/subscription_items/{$licensed->id}/usage_record_summaries", $this->restrictedHeaders(['customers' => 'read']))->assertStatus(403);
    }
}
