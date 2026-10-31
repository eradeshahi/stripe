<?php

namespace Tests\Feature\Probe;

use Carbon\CarbonImmutable;
use Tests\TestCase;

class CoreRenewalProbeTest extends TestCase
{
    public function test_meter_events_for_a_test_clock_customer_are_billed_on_the_clock_renewal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        $h = $this->apiHeaders();
        $start = CarbonImmutable::parse('2027-01-01 00:00:00');

        $meter = $this->postJson('/v1/billing/meters', ['display_name' => 'Calls', 'event_name' => 'api_call', 'default_aggregation' => ['formula' => 'sum']], $h)->json('id');
        $price = $this->postJson('/v1/prices', ['product' => $this->makeProduct()->id, 'unit_amount' => 5, 'currency' => 'usd',
            'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter]], $h)->assertOk()->json('id');
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $start->getTimestamp()], $h)->json('id');
        $customer = $this->postJson('/v1/customers', ['test_clock' => $clock], $h)->json('id');
        $sub = $this->postJson('/v1/subscriptions', ['customer' => $customer, 'items' => [['price' => $price]], 'payment_behavior' => 'allow_incomplete'], $h)->assertOk()->json('id');

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $start->addDays(10)->getTimestamp()], $h)->assertOk();
        // Sent "now" for a clock customer: it must count in the clock's current period.
        $this->postJson('/v1/billing/meter_events', ['event_name' => 'api_call', 'payload' => ['stripe_customer_id' => $customer, 'value' => '100']], $h)->assertOk();
        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $start->addMonth()->addHours(2)->getTimestamp()], $h)->assertOk();

        $invoice = $this->getJson('/v1/subscriptions/'.$sub, $h)->json('latest_invoice');
        $this->assertSame(500, $this->getJson("/v1/invoices/{$invoice}", $h)->json('total'));
    }

    public function test_settling_another_invoice_of_an_incomplete_subscription_does_not_activate_it(): void
    {
        $h = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $sub = $this->postJson('/v1/subscriptions', ['customer' => $customer->id, 'items' => [['price' => $this->makePrice()->id]]], $h)->assertOk();

        // An empty manual invoice on the subscription is paid at finalization; the first invoice is still open.
        $other = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'subscription' => $sub->json('id')], $h)->json('id');
        $this->postJson("/v1/invoices/{$other}/finalize", [], $h)->assertOk()->assertJsonPath('status', 'paid');

        $this->assertSame('open', $this->getJson('/v1/invoices/'.$sub->json('latest_invoice'), $h)->json('status'));
        $this->getJson('/v1/subscriptions/'.$sub->json('id'), $h)->assertJsonPath('status', 'incomplete');
    }
}
