<?php

namespace Tests\Feature\Probe;

use Tests\TestCase;

class FreshSetupProbeTest extends TestCase
{
    public function test_subscription_item_routes_run_at_the_test_clock_time(): void
    {
        $frozen = now()->subDays(20)->getTimestamp();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $frozen], $this->apiHeaders())->assertOk()->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'clock@example.com', 'test_clock' => $clock], $this->apiHeaders())->assertOk()->json('id');
        $subscription = $this->postJson('/v1/subscriptions', [
            'customer' => $customer,
            'items' => [['price' => $this->makePrice()->id]],
            'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders())->assertOk()->json();

        $this->postJson("/v1/subscription_items/{$subscription['items']['data'][0]['id']}", [
            'quantity' => 2,
            'proration_behavior' => 'always_invoice',
        ], $this->apiHeaders())->assertOk();

        $invoice = $this->getJson("/v1/invoices?subscription={$subscription['id']}&limit=1", $this->apiHeaders())->json('data.0');
        $this->assertSame('subscription_update', $invoice['billing_reason']);
        $this->assertSame($frozen, $invoice['created']);
    }
}
