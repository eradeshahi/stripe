<?php

namespace Tests\Feature\Platform;

use App\Billing\Exceptions\BillingException;
use App\Billing\Jobs\DeliverWebhook;
use App\Billing\Support\BillingContext;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Subscription;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    public function test_another_account_cannot_read_a_customer(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->createAccount();

        $this->getJson("/v1/customers/{$customer->id}", $this->apiHeaders(account: $other))
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'resource_missing');

        $this->getJson('/v1/customers', $this->apiHeaders(account: $other))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/v1/customers/{$customer->id}", $this->apiHeaders())->assertOk()->assertJsonPath('id', $customer->id);
    }

    public function test_body_references_to_unknown_and_foreign_ids_are_the_same_400(): void
    {
        $customer = $this->makeCustomer();
        $other = $this->createAccount();
        $headers = $this->apiHeaders(account: $other);

        $foreign = $this->postJson('/v1/subscriptions', ['customer' => $customer->id, 'items' => [['price' => 'price_x']]], $headers);
        $unknown = $this->postJson('/v1/subscriptions', ['customer' => 'cus_nope', 'items' => [['price' => 'price_x']]], $headers);

        foreach ([[$foreign, $customer->id], [$unknown, 'cus_nope']] as [$response, $id]) {
            $response->assertStatus(400)
                ->assertJsonPath('error.type', 'invalid_request_error')
                ->assertJsonPath('error.code', 'resource_missing')
                ->assertJsonPath('error.param', 'customer')
                ->assertJsonPath('error.message', "No such customer: '{$id}'");
        }

        $this->getJson('/v1/customers/cus_nope', $headers)->assertStatus(404)->assertJsonPath('error.code', 'resource_missing');
    }

    public function test_test_key_cannot_read_live_data_and_vice_versa(): void
    {
        $live = $this->inMode(true, fn () => $this->makeCustomer(['name' => 'Live Larry']));
        $test = $this->makeCustomer(['name' => 'Test Tina']);

        $this->getJson("/v1/customers/{$live->id}", $this->apiHeaders())->assertStatus(404);
        $this->getJson("/v1/customers/{$test->id}", $this->apiHeaders(livemode: true))->assertStatus(404);

        $this->getJson('/v1/customers', $this->apiHeaders(livemode: true))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Live Larry')
            ->assertJsonPath('data.0.livemode', true)
            ->assertJsonCount(1, 'data');
    }

    public function test_events_only_reach_endpoints_of_the_same_account_and_mode(): void
    {
        Queue::fake();
        $other = $this->createAccount();

        $mine = WebhookEndpoint::create(['url' => 'https://a.test/hook', 'secret' => 'whsec_a', 'enabled_events' => ['*']]);
        $live = $this->inMode(true, fn () => WebhookEndpoint::create(['url' => 'https://a.test/live', 'secret' => 'whsec_l', 'enabled_events' => ['*']]));
        $foreign = $this->inMode(false, fn () => WebhookEndpoint::create(['url' => 'https://b.test/hook', 'secret' => 'whsec_b', 'enabled_events' => ['*']]), $other);

        $this->postJson('/v1/customers', ['name' => 'Evt'], $this->apiHeaders())->assertOk();

        $deliveries = WebhookDelivery::withoutGlobalScopes()->get();
        $this->assertCount(1, $deliveries);
        $this->assertSame($mine->id, $deliveries->first()->webhook_endpoint_id);
        $this->assertSame($this->billingAccount()->id, Event::withoutGlobalScopes()->first()->account_id);
        $this->assertNotContains($live->id, $deliveries->pluck('webhook_endpoint_id'));
        $this->assertNotContains($foreign->id, $deliveries->pluck('webhook_endpoint_id'));
        Queue::assertPushed(DeliverWebhook::class, 1);
    }

    public function test_queries_fail_closed_without_a_context(): void
    {
        $this->makeCustomer();

        app(BillingContext::class)->clear();
        $this->assertSame(0, Customer::query()->count());

        $this->expectException(LogicException::class);
        Customer::create(['name' => 'Orphan']);
    }

    public function test_a_write_cannot_target_another_account(): void
    {
        $other = $this->createAccount();

        $this->expectException(LogicException::class);
        Customer::create(['name' => 'Smuggled', 'account_id' => $other->id, 'livemode' => false]);
    }

    public function test_foreign_keys_cannot_point_at_another_account_or_mode(): void
    {
        $foreign = $this->inMode(false, fn () => $this->makeCustomer(), $this->createAccount());
        $live = $this->inMode(true, fn () => $this->makeCustomer());

        foreach ([$foreign, $live] as $customer) {
            try {
                Subscription::create(['customer_id' => $customer->id, 'status' => 'active', 'collection_method' => 'send_invoice']);
                $this->fail('A subscription was created for a customer outside the active account and mode.');
            } catch (BillingException $e) {
                $this->assertSame('resource_missing', $e->errorCode);
            }
        }

        $this->assertSame(0, Subscription::withoutGlobalScopes()->count());
    }

    public function test_a_row_loaded_for_one_account_cannot_be_written_from_another(): void
    {
        $customer = $this->makeCustomer();

        $this->expectException(LogicException::class);
        $this->inMode(false, fn () => $customer->update(['name' => 'Hijacked']), $this->createAccount());
    }

    public function test_restricted_keys_cannot_reach_routes_without_a_declared_scope(): void
    {
        Route::middleware(['api', 'billing.auth'])->get('v1/unscoped_probe', fn () => ['ok' => true]);

        $this->getJson('/v1/unscoped_probe', $this->restrictedHeaders(['*' => 'write']))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'api_key_permission_denied');
        $this->getJson('/v1/unscoped_probe', $this->apiHeaders())->assertOk();
    }
}
