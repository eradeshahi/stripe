<?php

namespace Tests\Feature\Probe;

use Tests\TestCase;

class CatalogKeysProbeTest extends TestCase
{
    public function test_event_payload_keeps_empty_metadata_as_an_object(): void
    {
        $this->postJson('/v1/customers', ['name' => 'Jenny'], $this->apiHeaders())->assertOk();

        $body = $this->getJson('/v1/events?type=customer.created', $this->apiHeaders())->assertOk()->getContent();

        $this->assertStringContainsString('"metadata":{}', $body);
        $this->assertStringNotContainsString('"metadata":[]', $body);
    }

    public function test_huge_add_invoice_items_quantity_is_rejected_instead_of_overflowing_the_invoice(): void
    {
        $setup = $this->makePrice([
            'type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'usage_type' => null, 'unit_amount' => 99999999,
        ]);

        $this->postJson('/v1/subscriptions', [
            'customer' => $this->makeCustomer()->id,
            'items' => [['price' => $this->makePrice()->id]],
            'add_invoice_items' => [['price' => $setup->id, 'quantity' => 999999999999]],
            'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders())->assertStatus(400);
    }

    public function test_empty_json_metadata_clears_all_keys(): void
    {
        $customer = $this->makeCustomer(['metadata' => ['plan' => 'gold', 'region' => 'eu']]);

        $this->postJson("/v1/customers/{$customer->id}", ['metadata' => (object) []], $this->apiHeaders())
            ->assertOk()
            ->assertJsonPath('metadata', []);
    }
}
