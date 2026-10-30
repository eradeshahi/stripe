<?php

namespace Tests\Feature\Checkout;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Event;
use Tests\TestCase;

class PortalCustomerUpdateTest extends TestCase
{
    private function configuration(array $features): array
    {
        return $this->postJson('/v1/billing_portal/configurations', ['features' => $features], $this->apiHeaders())->assertOk()->json();
    }

    private function openPortal(Customer $customer, array $params = []): string
    {
        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id] + $params, $this->apiHeaders())->assertOk()->json();

        return $this->get($session['url'])->assertRedirect()->getCookie('portal_session')->getValue();
    }

    public function test_allowed_fields_are_updated_and_others_ignored(): void
    {
        $config = $this->configuration(['customer_update' => ['enabled' => true, 'allowed_updates' => ['name', 'address']]]);
        $customer = $this->makeCustomer();
        $cookie = $this->openPortal($customer, ['configuration' => $config['id']]);

        $this->withCookie('portal_session', $cookie)->get('/portal')->assertSee('/portal/customer', false);
        $this->withCookie('portal_session', $cookie)->get('/portal/customer')->assertOk()->assertSee('address[line1]', false)->assertDontSee('name="email"', false);

        $this->withCookie('portal_session', $cookie)->post('/portal/customer', [
            'name' => 'Jenny R.',
            'email' => 'attacker@example.com',
            'phone' => '555',
            'address' => ['line1' => '1 Main St', 'city' => 'Paris', 'country' => 'FR'],
        ])->assertRedirect('/portal');

        $fresh = $customer->fresh();
        $this->assertSame('Jenny R.', $fresh->name);
        $this->assertSame('1 Main St', $fresh->address['line1']);
        $this->assertSame('jenny@example.com', $fresh->email);
        $this->assertNull($fresh->phone);

        $event = Event::query()->where('type', 'customer.updated')->firstOrFail();
        $this->assertSame($customer->id, $event->data['id']);
        $this->assertSame('portal:'.$customer->id, AuditLog::query()->where('action', 'customer.updated')->firstOrFail()->user_email);

        $this->withCookie('portal_session', $cookie)->post('/portal/customer', ['name' => 'X', 'address' => ['country' => 'FRA']])->assertSessionHasErrors('address.country');
        $this->assertSame('Jenny R.', $customer->fresh()->name);
    }

    public function test_disabled_feature_is_refused_and_customer_update_flow_completes(): void
    {
        $customer = $this->makeCustomer();
        $cookie = $this->openPortal($customer);

        $this->withCookie('portal_session', $cookie)->get('/portal/customer')->assertStatus(403);
        $this->withCookie('portal_session', $cookie)->post('/portal/customer', ['name' => 'Nope'])->assertStatus(403);
        $this->assertSame('Jenny Rosen', $customer->fresh()->name);

        $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id, 'flow_data' => ['type' => 'customer_update']], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'portal_feature_disabled');

        $config = $this->configuration(['customer_update' => ['enabled' => true, 'allowed_updates' => ['phone']]]);
        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id, 'configuration' => $config['id'], 'flow_data' => [
            'type' => 'customer_update',
            'after_completion' => ['type' => 'hosted_confirmation', 'hosted_confirmation' => ['custom_message' => 'Thanks, saved.']],
        ]], $this->apiHeaders())->assertOk()->json();

        $opened = $this->get($session['url'])->assertRedirect('/portal/customer');
        $this->withCookie('portal_session', $opened->getCookie('portal_session')->getValue())->post('/portal/customer', ['phone' => '555-0100'])->assertOk()->assertSee('Thanks, saved.');
        $this->assertSame('555-0100', $customer->fresh()->phone);
    }

    public function test_update_confirm_flow_applies_the_price_once_and_rejects_unlisted_prices(): void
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

        $this->postJson('/v1/coupons', ['id' => 'WELCOME', 'percent_off' => 10], $this->apiHeaders())->assertOk();

        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $current);
        $item = $subscription->items()->firstOrFail();
        $flow = fn (string $price) => ['configuration' => $config['id'], 'flow_data' => [
            'type' => 'subscription_update_confirm',
            'subscription_update_confirm' => ['subscription' => $subscription->id, 'items' => [['id' => $item->id, 'price' => $price]], 'discounts' => [['coupon' => 'WELCOME']]],
        ]];

        $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id] + $flow($outsider->id), $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'parameter_invalid');

        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id] + $flow($upgrade->id), $this->apiHeaders())->assertOk()->json();
        $opened = $this->get($session['url'])->assertRedirect("/portal/subscriptions/{$subscription->id}/update/confirm");
        $cookie = $opened->getCookie('portal_session')->getValue();

        $this->withCookie('portal_session', $cookie)->get("/portal/subscriptions/{$subscription->id}/update/confirm")->assertOk()->assertSee('Confirm');
        $this->assertSame($current->id, $item->fresh()->price_id);

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update/confirm", ['price' => $outsider->id])->assertRedirect('/portal');
        $this->assertSame($upgrade->id, $item->fresh()->price_id);
        $this->assertSame(1, Discount::query()->where('subscription_id', $subscription->id)->count());
        $this->assertSame('portal:'.$customer->id, AuditLog::query()->where('action', 'portal.subscription_update_confirm')->firstOrFail()->user_email);

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update/confirm")->assertSessionHas('error');
    }

    public function test_promotion_code_is_validated_through_its_restrictions(): void
    {
        $headers = $this->apiHeaders();
        $this->postJson('/v1/coupons', ['id' => 'TENOFF', 'percent_off' => 10], $headers)->assertOk();
        $this->postJson('/v1/promotion_codes', ['coupon' => 'TENOFF', 'code' => 'SAVE10'], $headers)->assertOk();
        $this->postJson('/v1/promotion_codes', ['coupon' => 'TENOFF', 'code' => 'NEWONLY', 'restrictions' => ['first_time_transaction' => true]], $headers)->assertOk();

        $config = $this->configuration(['subscription_update' => ['enabled' => true, 'default_allowed_updates' => ['promotion_code']]]);
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        $this->makeSubscription($customer);
        $cookie = $this->openPortal($customer, ['configuration' => $config['id']]);
        $apply = fn (string $code) => $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/promotion_code", ['promotion_code' => $code]);

        $this->withCookie('portal_session', $cookie)->get('/portal')->assertSee('promotion_code', false);

        $apply('BOGUS')->assertSessionHas('error', 'This promotion code is not valid.');
        $apply('NEWONLY')->assertSessionHas('error');
        $this->assertSame(0, Discount::query()->where('subscription_id', $subscription->id)->count());

        $apply('save10')->assertRedirect('/portal')->assertSessionHas('status');
        $this->assertSame(1, Discount::query()->where('subscription_id', $subscription->id)->count());

        $plain = $this->configuration(['subscription_update' => ['enabled' => true, 'default_allowed_updates' => ['price'], 'products' => [['product' => $subscription->items()->first()->price->product_id, 'prices' => [$subscription->items()->first()->price_id]]]]]);
        $other = $this->openPortal($customer, ['configuration' => $plain['id']]);
        $this->withCookie('portal_session', $other)->post("/portal/subscriptions/{$subscription->id}/promotion_code", ['promotion_code' => 'SAVE10'])->assertSessionHas('error');
    }
}
