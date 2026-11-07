<?php

namespace Tests\Feature\PaymentLinks;

use App\Models\PaymentGateway;
use App\Models\PaymentLink;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

class PaymentLinkGatewayRecheckTest extends TestCase
{
    public function test_removing_the_trial_needs_a_gateway_that_can_collect_as_creation_does(): void
    {
        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
        $headers = $this->apiHeaders();
        $link = $this->postJson('/v1/payment_links', [
            'line_items' => [['price' => $this->makePrice()->id]], 'subscription_data' => ['trial_period_days' => 7],
        ], $headers)->assertOk()->json();

        $this->postJson("/v1/payment_links/{$link['id']}", ['metadata' => ['a' => 'b']], $headers)->assertOk();
        $this->postJson("/v1/payment_links/{$link['id']}", ['subscription_data' => ['trial_period_days' => '']], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->assertSame(7, PaymentLink::query()->find($link['id'])->subscription_data['trial_period_days']);

        PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k'], 'currencies' => ['irr']]);
        $this->postJson("/v1/payment_links/{$link['id']}", ['subscription_data' => ['trial_period_days' => '']], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');

        PaymentGateway::query()->update(['currencies' => null]);
        $this->postJson("/v1/payment_links/{$link['id']}", ['subscription_data' => ['trial_period_days' => '']], $headers)->assertOk()
            ->assertJsonPath('subscription_data.trial_period_days', null);

        // Reactivating a link that pays at once is checked too; deactivating never is.
        PaymentGateway::query()->delete();
        $this->postJson("/v1/payment_links/{$link['id']}", ['active' => false], $headers)->assertOk();
        $this->postJson("/v1/payment_links/{$link['id']}", ['active' => true], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->assertFalse(PaymentLink::query()->find($link['id'])->active);
    }
}
