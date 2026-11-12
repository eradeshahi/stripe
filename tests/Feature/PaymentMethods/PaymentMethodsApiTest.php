<?php

namespace Tests\Feature\PaymentMethods;

use App\Billing\Services\BillingEngine;
use App\Models\Event;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class PaymentMethodsApiTest extends TestCase
{
    private const CARD = ['type' => 'card', 'provider' => 'external', 'provider_reference' => 'tok_card_1', 'card' => ['brand' => 'Visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]];

    public function test_create_retrieve_update_and_list(): void
    {
        $headers = $this->apiHeaders();

        $card = $this->postJson('/v1/payment_methods', self::CARD + ['billing_details' => ['name' => 'Jenny', 'address' => ['country' => 'US']], 'metadata' => ['k' => 'v']], $headers)
            ->assertOk()
            ->assertJsonPath('object', 'payment_method')
            ->assertJsonPath('type', 'card')
            ->assertJsonPath('origin', 'api')
            ->assertJsonPath('card.brand', 'visa')
            ->assertJsonPath('card.last4', '4242')
            ->assertJsonPath('billing_details.address.country', 'US')
            ->assertJsonPath('billing_details.address.city', null)
            ->assertJsonPath('customer', null)
            ->json();

        $this->assertStringStartsWith('pm_', $card['id']);

        $external = $this->postJson('/v1/payment_methods', ['type' => 'external', 'provider' => 'bank_x', 'provider_reference' => 'mandate_9'], $headers)
            ->assertOk()->assertJsonPath('provider', 'bank_x')->assertJsonMissingPath('card')->json();

        $this->getJson("/v1/payment_methods/{$card['id']}", $headers)->assertOk()->assertJsonPath('provider_reference', 'tok_card_1');

        $this->postJson("/v1/payment_methods/{$card['id']}", ['billing_details' => ['name' => null, 'email' => 'j@example.com'], 'metadata' => ['k' => '', 'n' => '1'], 'card' => ['exp_year' => 2031]], $headers)
            ->assertOk()
            ->assertJsonPath('billing_details.name', null)
            ->assertJsonPath('billing_details.email', 'j@example.com')
            ->assertJsonPath('billing_details.address.country', 'US')
            ->assertJsonPath('card.exp_year', 2031)
            ->assertJsonPath('card.exp_month', 12)
            ->assertJsonPath('metadata', ['n' => '1']);

        $previous = $this->previous('payment_method.updated', $card['id']);
        $this->assertSame(2030, $previous['card']['exp_year']);
        $this->assertSame('Jenny', $previous['billing_details']['name']);
        $this->postJson("/v1/payment_methods/{$external['id']}", ['card' => ['exp_year' => 2031]], $headers)->assertStatus(400)->assertJsonPath('error.param', 'card');
        $this->postJson("/v1/payment_methods/{$card['id']}", ['provider_reference' => 'other'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $this->getJson('/v1/payment_methods?type=external', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $external['id']);
        $this->getJson('/v1/payment_methods', $headers)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/v1/payment_methods?type=sepa', $headers)->assertStatus(400);
    }

    public function test_validation_and_duplicate_tokens(): void
    {
        $headers = $this->apiHeaders();

        $this->postJson('/v1/payment_methods', ['type' => 'card', 'provider_reference' => 't'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'card');
        $this->postJson('/v1/payment_methods', ['type' => 'external', 'provider_reference' => 't'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'provider');
        $this->postJson('/v1/payment_methods', ['type' => 'external', 'provider' => 'x', 'provider_reference' => 't', 'card' => self::CARD['card']], $headers)->assertStatus(400)->assertJsonPath('error.param', 'card');
        $this->postJson('/v1/payment_methods', ['type' => 'card', 'provider_reference' => 't', 'card' => ['brand' => 'visa', 'last4' => '4242424242424242', 'exp_month' => 13, 'exp_year' => 2030]], $headers)->assertStatus(400);
        $this->postJson('/v1/payment_methods', self::CARD + ['number' => '4242424242424242'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
        $this->postJson('/v1/payment_methods', ['card' => self::CARD['card'] + ['number' => '4242424242424242']] + self::CARD, $headers)->assertStatus(400)->assertJsonPath('error.param', 'card[number]');
        $this->postJson('/v1/payment_methods', self::CARD + ['billing_details' => ['nickname' => 'x']], $headers)->assertStatus(400)->assertJsonPath('error.param', 'billing_details');
        $this->postJson('/v1/payment_methods', self::CARD + ['billing_details' => ['address' => ['district' => 'x']]], $headers)->assertStatus(400)->assertJsonPath('error.param', 'billing_details.address');
        $this->assertSame(0, PaymentMethod::query()->count());

        $id = $this->postJson('/v1/payment_methods', self::CARD, $headers)->assertOk()->json('id');
        $this->postJson('/v1/payment_methods', self::CARD, $headers)->assertStatus(400)->assertJsonPath('error.code', 'resource_already_exists');
        $this->postJson("/v1/payment_methods/{$id}", ['card' => ['last4' => '1111']], $headers)->assertStatus(400)->assertJsonPath('error.param', 'card[last4]');
    }

    public function test_attach_and_detach_are_final_and_emit_events(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $other = $this->makeCustomer(['email' => 'o@example.com']);
        $id = $this->postJson('/v1/payment_methods', self::CARD, $headers)->json('id');

        $this->postJson("/v1/payment_methods/{$id}/attach", ['customer' => 'cus_missing'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
        $this->postJson("/v1/payment_methods/{$id}/detach", [], $headers)->assertStatus(400);

        $this->postJson("/v1/payment_methods/{$id}/attach", ['customer' => $customer->id], $headers)->assertOk()->assertJsonPath('customer', $customer->id);
        $this->postJson("/v1/payment_methods/{$id}/attach", ['customer' => $customer->id], $headers)->assertOk();
        $this->postJson("/v1/payment_methods/{$id}/attach", ['customer' => $other->id], $headers)->assertStatus(400);

        $this->getJson("/v1/payment_methods?customer={$customer->id}", $headers)->assertJsonCount(1, 'data');
        $this->getJson("/v1/customers/{$customer->id}/payment_methods", $headers)->assertJsonCount(1, 'data');
        $this->getJson("/v1/customers/{$other->id}/payment_methods", $headers)->assertJsonCount(0, 'data');
        $this->getJson("/v1/customers/{$customer->id}/payment_methods/{$id}", $headers)->assertOk()->assertJsonPath('id', $id);
        $this->getJson("/v1/customers/{$other->id}/payment_methods/{$id}", $headers)->assertNotFound()->assertJsonPath('error.code', 'resource_missing');
        $this->getJson("/v1/payment_methods/{$id}?expand[]=customer", $headers)->assertJsonPath('customer.id', $customer->id);

        $this->postJson("/v1/payment_methods/{$id}/detach", [], $headers)->assertOk()->assertJsonPath('customer', null);
        $this->postJson("/v1/payment_methods/{$id}/attach", ['customer' => $customer->id], $headers)->assertStatus(400);

        $this->assertSame(1, Event::where('type', 'payment_method.attached')->where('object_id', $id)->count());
        $this->assertSame($customer->id, $this->previous('payment_method.detached', $id)['customer']);
    }

    public function test_defaults_must_be_attached_payment_methods_of_the_customer(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $mine = $this->makePaymentMethod($customer);
        $theirs = $this->makePaymentMethod($this->makeCustomer(['email' => 'o@example.com']));
        $loose = $this->makePaymentMethod();

        foreach (['pm_free_text', $theirs->id, $loose->id] as $bad) {
            $this->postJson("/v1/customers/{$customer->id}", ['invoice_settings' => ['default_payment_method' => $bad]], $headers)
                ->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'invoice_settings[default_payment_method]');
        }

        $this->postJson('/v1/customers', ['invoice_settings' => ['default_payment_method' => $mine->id]], $headers)->assertStatus(400);
        $this->postJson("/v1/customers/{$customer->id}", ['invoice_settings' => ['default_payment_method' => $mine->id]], $headers)->assertOk();

        $subscription = $this->makeSubscription($customer);
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['default_payment_method' => $theirs->id], $headers)->assertStatus(400)->assertJsonPath('error.param', 'default_payment_method');
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['default_payment_method' => $mine->id], $headers)->assertOk()->assertJsonPath('default_payment_method', $mine->id);
        $this->postJson('/v1/subscriptions', ['customer' => $customer->id, 'items' => [['price' => $this->makePrice()->id]], 'collection_method' => 'send_invoice', 'default_payment_method' => 'pm_free_text'], $headers)->assertStatus(400);
        $this->postJson('/v1/subscription_schedules', ['customer' => $customer->id, 'phases' => [['items' => [['price' => $this->makePrice()->id]], 'default_payment_method' => $theirs->id]]], $headers)->assertStatus(400);

        $this->postJson("/v1/subscriptions/{$subscription->id}", ['default_payment_method' => null], $headers)->assertOk()->assertJsonPath('default_payment_method', null);
    }

    public function test_schedules_keep_running_and_stay_editable_after_their_payment_method_is_detached(): void
    {
        $start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($start);
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        [$first, $second] = [$this->makePaymentMethod($customer), $this->makePaymentMethod($customer)];
        $phases = [
            ['items' => [['price' => $this->makePrice()->id]], 'iterations' => 1, 'default_payment_method' => $first->id],
            ['items' => [['price' => $this->makePrice(['unit_amount' => 2500])->id]], 'iterations' => 1, 'default_payment_method' => $second->id],
        ];
        $settings = ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 7]];
        $schedule = $this->postJson('/v1/subscription_schedules', ['customer' => $customer->id, 'phases' => $phases, 'default_settings' => $settings], $headers)->assertOk()->json();
        $this->assertSame($first->id, Subscription::query()->findOrFail($schedule['subscription'])->default_payment_method);

        $this->postJson("/v1/payment_methods/{$second->id}/detach", [], $headers)->assertOk();

        // Echoing a stored id back is fine; a new one must still be attached.
        $this->postJson("/v1/subscription_schedules/{$schedule['id']}", ['phases' => $phases], $headers)->assertOk();
        $phases[1]['default_payment_method'] = $this->makePaymentMethod()->id;
        $this->postJson("/v1/subscription_schedules/{$schedule['id']}", ['phases' => $phases], $headers)->assertStatus(400)->assertJsonPath('error.param', 'phases[1][default_payment_method]');

        $this->travelTo($start->addMonth()->addMinute());
        app(BillingEngine::class)->run();

        $this->assertSame(1, SubscriptionSchedule::query()->findOrFail($schedule['id'])->current_phase_position);
        $this->assertSame(2500, Subscription::query()->findOrFail($schedule['subscription'])->items()->firstOrFail()->price->unit_amount);
    }

    public function test_detaching_clears_the_defaults_that_pointed_at_it(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer);
        $this->postJson("/v1/customers/{$customer->id}", ['invoice_settings' => ['default_payment_method' => $method->id]], $headers)->assertOk();
        $subscription = $this->makeSubscription($customer, options: ['default_payment_method' => $method->id]);

        $this->assertTrue($subscription->hasPaymentMethod());

        $this->postJson("/v1/payment_methods/{$method->id}/detach", [], $headers)->assertOk();

        $this->assertNull($customer->refresh()->invoiceSettings()['default_payment_method']);
        $this->assertNull($subscription->refresh()->default_payment_method);
        $this->assertFalse($subscription->hasPaymentMethod());
        $this->assertSame($method->id, $this->previous('customer.subscription.updated', $subscription->id)['default_payment_method']);
    }

    public function test_deleting_a_customer_detaches_its_payment_methods(): void
    {
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer);

        $this->deleteJson("/v1/customers/{$customer->id}", [], $this->apiHeaders())->assertOk();

        $this->assertNull($method->refresh()->customer_id);
        $this->assertNotNull($method->detached_at);
    }

    public function test_scopes_and_tenant_isolation(): void
    {
        $method = $this->makePaymentMethod($this->makeCustomer());
        $read = $this->restrictedHeaders(['payment_methods' => 'read']);

        $this->getJson("/v1/payment_methods/{$method->id}", $read)->assertOk();
        $this->postJson('/v1/payment_methods', self::CARD, $read)->assertStatus(403);
        $this->getJson("/v1/payment_methods/{$method->id}", $this->restrictedHeaders(['customers' => 'read']))->assertStatus(403);
        $this->getJson("/v1/payment_methods/{$method->id}?expand[]=customer", $read)->assertStatus(403);
        $this->postJson('/v1/payment_methods', self::CARD, $this->restrictedHeaders(['payment_methods' => 'write']))->assertOk();

        $other = $this->createAccount('Other Co');
        $this->getJson("/v1/payment_methods/{$method->id}", $this->apiHeaders(account: $other))->assertNotFound();
        $this->getJson("/v1/payment_methods/{$method->id}", $this->apiHeaders(livemode: true))->assertNotFound();
        $this->postJson("/v1/payment_methods/{$method->id}/attach", ['customer' => $this->makeCustomer(['email' => 'x@example.com'])->id], $this->apiHeaders(account: $other))->assertNotFound();
        $this->assertSame(1, PaymentMethod::query()->where('provider_reference', self::CARD['provider_reference'])->count());
    }

    /** @return array<string, mixed> */
    private function previous(string $type, string $objectId): array
    {
        return Event::where('type', $type)->where('object_id', $objectId)->latest('id')->firstOrFail()->previous_attributes;
    }
}
