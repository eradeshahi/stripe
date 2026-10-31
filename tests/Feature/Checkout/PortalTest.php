<?php

namespace Tests\Feature\Checkout;

use App\Billing\Services\BillingEngine;
use App\Models\BillingPortalConfiguration;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;
use Tests\TestCase;

class PortalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    private function configuration(array $features): array
    {
        return $this->postJson('/v1/billing_portal/configurations', ['features' => $features], $this->apiHeaders())->assertOk()->json();
    }

    private function openPortal(Customer $customer, array $params = []): string
    {
        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id] + $params, $this->apiHeaders())->assertOk()->json();
        $response = $this->get($session['url'])->assertRedirect();

        return $response->getCookie('portal_session')->getValue();
    }

    public function test_configuration_defaults_validation_and_merge(): void
    {
        $list = $this->getJson('/v1/billing_portal/configurations?is_default=true', $this->apiHeaders())->assertOk()->json();
        $this->assertCount(1, $list['data']);
        $this->assertTrue($list['data'][0]['features']['invoice_history']['enabled']);
        $this->assertFalse($list['data'][0]['features']['subscription_cancel']['enabled']);

        $this->postJson("/v1/billing_portal/configurations/{$list['data'][0]['id']}", ['active' => false], $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/billing_portal/configurations', ['features' => ['subscription_cancel' => ['enabled' => true, 'proration_behavior' => 'always_invoice']]], $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/billing_portal/configurations', ['features' => ['subscription_update' => ['enabled' => true, 'default_allowed_updates' => ['price']]]], $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/billing_portal/configurations', ['features' => ['payment_method_update' => ['enabled' => true]]], $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/billing_portal/configurations', ['default_return_url' => 'http://evil.example.com'], $this->apiHeaders())->assertStatus(400);

        $created = $this->configuration(['subscription_cancel' => ['enabled' => true, 'cancellation_reason' => ['enabled' => true, 'options' => ['too_expensive']]]]);
        $updated = $this->postJson("/v1/billing_portal/configurations/{$created['id']}", ['features' => ['subscription_cancel' => ['mode' => 'immediately']]], $this->apiHeaders())->assertOk()->json();

        $this->assertSame('immediately', $updated['features']['subscription_cancel']['mode']);
        $this->assertSame(['too_expensive'], $updated['features']['subscription_cancel']['cancellation_reason']['options']);
        $this->assertTrue($updated['features']['invoice_history']['enabled']);
    }

    public function test_session_link_is_single_use_and_tenant_scoped(): void
    {
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer);

        $foreign = $this->inMode(false, fn () => $this->makeCustomer(), $this->createAccount('Other'));
        $this->postJson('/v1/billing_portal/sessions', ['customer' => $foreign->id], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'customer');
        $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id, 'flow_data' => ['type' => 'subscription_cancel', 'subscription_cancel' => ['subscription' => 'sub_x']]], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'portal_feature_disabled');

        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id], $this->apiHeaders())->assertOk()->json();
        $this->assertSame('billing_portal.session', $session['object']);

        $this->get('/portal')->assertStatus(410);

        $opened = $this->get($session['url'])->assertRedirect('/portal');
        $cookie = $opened->getCookie('portal_session')->getValue();
        $this->get($session['url'])->assertStatus(410);

        $this->withCookie('portal_session', $cookie)->get('/portal')->assertOk()->assertSee('Pro plan')->assertSee('Renews on');

        $this->travel(61)->minutes();
        $this->withCookie('portal_session', $cookie)->get('/portal')->assertStatus(410);
    }

    public function test_unopened_link_expires_after_five_minutes(): void
    {
        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $this->makeCustomer()->id], $this->apiHeaders())->json();

        $this->travel(6)->minutes();

        $this->get($session['url'])->assertStatus(410);
    }

    public function test_customer_cancels_at_period_end_and_can_undo(): void
    {
        $this->getJson('/v1/billing_portal/configurations', $this->apiHeaders())->assertOk();
        $default = BillingPortalConfiguration::query()->where('default_flag', true)->firstOrFail();
        $this->postJson("/v1/billing_portal/configurations/{$default->id}", ['features' => ['subscription_cancel' => ['enabled' => true, 'cancellation_reason' => ['enabled' => true, 'options' => ['too_expensive']]]]], $this->apiHeaders())->assertOk();

        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        $cookie = $this->openPortal($customer);

        $this->withCookie('portal_session', $cookie)->get("/portal/subscriptions/{$subscription->id}/cancel")->assertOk()->assertSee('Too expensive');
        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/cancel", ['feedback' => 'bogus'])->assertSessionHas('error');
        $this->assertFalse($subscription->fresh()->cancel_at_period_end);

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/cancel", ['feedback' => 'too_expensive', 'comment' => 'pricey'])->assertRedirect('/portal');

        $fresh = $subscription->fresh();
        $this->assertTrue($fresh->cancel_at_period_end);
        $this->assertSame('too_expensive', $fresh->cancellation_details['feedback']);

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/reactivate")->assertRedirect('/portal');
        $this->assertFalse($subscription->fresh()->cancel_at_period_end);
    }

    public function test_plan_switch_is_limited_to_configured_prices_and_pay_now_redirects(): void
    {
        $product = $this->makeProduct();
        $current = $this->makePrice(['product' => $product]);
        $upgrade = $this->makePrice(['product' => $product, 'unit_amount' => 2000]);
        $outsider = $this->makePrice(['unit_amount' => 3000]);

        $config = $this->configuration(['subscription_update' => [
            'enabled' => true,
            'default_allowed_updates' => ['price'],
            'proration_behavior' => 'none',
            'products' => [['product' => $product->id, 'prices' => [$current->id, $upgrade->id]]],
        ]]);

        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $current);
        $cookie = $this->openPortal($customer, ['configuration' => $config['id']]);

        $this->withCookie('portal_session', $cookie)->get("/portal/subscriptions/{$subscription->id}/update")->assertOk()->assertSee($upgrade->id, false)->assertDontSee($outsider->id, false);
        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $outsider->id])->assertSessionHas('error');
        $this->assertSame($current->id, $subscription->fresh()->items()->first()->price_id);

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $upgrade->id])->assertRedirect('/portal');
        $this->assertSame($upgrade->id, $subscription->fresh()->items()->first()->price_id);

        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->where('status', 'open')->firstOrFail();
        $response = $this->withCookie('portal_session', $cookie)->post("/portal/invoices/{$invoice->id}/pay");
        $this->assertStringStartsWith('https://payments.test/checkout/', $response->headers->get('Location'));

        $other = $this->inMode(false, function () {
            $customer = $this->makeCustomer(['email' => 'x@example.com']);

            return $this->makeSubscription($customer);
        }, $this->createAccount('Rival'));
        $this->assertSame(0, Subscription::query()->whereKey($other->id)->count());
        $this->withCookie('portal_session', $cookie)->get("/portal/subscriptions/{$other->id}/update")->assertNotFound();
    }

    public function test_downgrade_is_scheduled_for_period_end_through_a_subscription_schedule(): void
    {
        $product = $this->makeProduct();
        $current = $this->makePrice(['product' => $product, 'unit_amount' => 2000]);
        $cheaper = $this->makePrice(['product' => $product, 'unit_amount' => 1000]);

        $config = $this->configuration(['subscription_update' => [
            'enabled' => true,
            'default_allowed_updates' => ['price'],
            'products' => [['product' => $product->id, 'prices' => [$current->id, $cheaper->id]]],
            'schedule_at_period_end' => ['conditions' => [['type' => 'decreasing_item_amount']]],
        ]]);

        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $current, ['payment_behavior' => 'allow_incomplete']);
        $cookie = $this->openPortal($customer, ['configuration' => $config['id']]);

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $cheaper->id])->assertRedirect('/portal');

        $subscription->refresh();
        $this->assertNotNull($subscription->schedule_id);
        $this->assertSame($current->id, $subscription->items()->first()->price_id);

        $this->postJson("/v1/subscriptions/{$subscription->id}", ['items' => [['id' => $subscription->items()->first()->id, 'price' => $cheaper->id]]], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'subscription_managed_by_schedule');

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        $this->assertSame($cheaper->id, $subscription->refresh()->items()->first()->price_id);
    }
}
