<?php

namespace Tests\Feature\Customers;

use App\Billing\Services\CustomerBalanceService;
use App\Billing\Services\InvoiceService;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use Tests\TestCase;

class CustomersTest extends TestCase
{
    public function test_create_update_and_list_filters(): void
    {
        $headers = $this->apiHeaders();

        $id = $this->postJson('/v1/customers', [
            'name' => 'Jenny Rosen',
            'email' => 'Jenny@Example.com',
            'address' => ['line1' => '1 Main St', 'country' => 'US'],
            'invoice_settings' => ['footer' => 'Thanks', 'custom_fields' => [['name' => 'PO', 'value' => '42']]],
            'metadata' => ['plan' => 'gold', 'tier' => '1'],
        ], $headers)->assertOk()
            ->assertJsonPath('object', 'customer')
            ->assertJsonPath('invoice_settings.default_payment_method', null)
            ->assertJsonPath('tax_exempt', 'none')
            ->json('id');

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', Customer::find($id)->invoice_prefix);

        $method = $this->makePaymentMethod(Customer::find($id));

        $this->postJson("/v1/customers/{$id}", [
            'phone' => '555',
            'invoice_settings' => ['footer' => null, 'default_payment_method' => $method->id],
            'metadata' => ['tier' => '', 'region' => 'eu'],
        ], $headers)->assertOk()
            ->assertJsonPath('invoice_settings.footer', null)
            ->assertJsonPath('invoice_settings.default_payment_method', $method->id)
            ->assertJsonPath('invoice_settings.custom_fields.0.name', 'PO')
            ->assertJsonPath('address.country', 'US')
            ->assertJsonPath('metadata', ['plan' => 'gold', 'region' => 'eu']);

        $event = Event::where('type', 'customer.updated')->latest('id')->first();
        $this->assertArrayHasKey('phone', $event->previous_attributes);

        $this->makeCustomer(['email' => 'other@example.com', 'external_id' => 'ext_1']);

        $this->getJson('/v1/customers?email=jenny@example.COM', $headers)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/v1/customers?external_id=ext_1', $headers)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/v1/customers?created[gte]='.(now()->timestamp + 100), $headers)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_validation_and_unknown_parameters(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer(['invoice_prefix' => 'TAKEN1']);
        $other = $this->makeCustomer();

        $this->postJson('/v1/customers', ['email' => 'nope'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'email');
        $this->postJson('/v1/customers', ['bogus' => 1], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
        $this->postJson("/v1/customers/{$other->id}", ['invoice_prefix' => 'TAKEN1'], $headers)->assertStatus(400)->assertJsonPath('error.param', 'invoice_prefix');
        $this->postJson("/v1/customers/{$customer->id}", ['balance' => 100], $headers)->assertStatus(400)->assertJsonPath('error.param', 'balance');
        $this->postJson("/v1/customers/{$customer->id}", ['invoice_settings' => ['custom_fields' => array_fill(0, 5, ['name' => 'a', 'value' => 'b'])]], $headers)->assertStatus(400);
    }

    public function test_delete_cancels_subscriptions_and_returns_a_stub(): void
    {
        $headers = $this->apiHeaders();
        $subscription = $this->makeSubscription();
        $customer = $subscription->customer;

        $this->deleteJson("/v1/customers/{$customer->id}", [], $headers)->assertOk()->assertExactJson(['id' => $customer->id, 'object' => 'customer', 'deleted' => true]);

        $this->assertSame('canceled', $subscription->refresh()->status->value);
        $this->assertTrue(Event::where('type', 'customer.deleted')->exists());
        $this->assertTrue(Event::where('type', 'customer.subscription.deleted')->exists());

        $this->getJson("/v1/customers/{$customer->id}", $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson('/v1/customers', $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/v1/customers/{$customer->id}", ['name' => 'x'], $headers)->assertStatus(404)->assertJsonPath('error.code', 'resource_missing');
        $this->postJson("/v1/customers/{$customer->id}/balance_transactions", ['amount' => 5, 'currency' => 'usd'], $headers)->assertStatus(404);
        $this->getJson("/v1/customers/{$customer->id}/balance_transactions", $headers)->assertOk();
    }

    public function test_balance_ledger_signs_currency_lock_and_immutability(): void
    {
        $headers = $this->apiHeaders();

        $id = $this->postJson('/v1/customers', ['balance' => -500, 'currency' => 'usd'], $headers)->assertOk()->assertJsonPath('balance', -500)->json('id');
        $this->assertSame(1, Event::where('type', 'customer.created')->count());

        $txn = $this->postJson("/v1/customers/{$id}/balance_transactions", ['amount' => 1200, 'currency' => 'usd', 'description' => 'fix', 'metadata' => ['a' => 'b']], $headers)
            ->assertOk()
            ->assertJsonPath('type', 'adjustment')
            ->assertJsonPath('ending_balance', 700)
            ->json();

        $this->assertStringStartsWith('cbtxn_', $txn['id']);
        $this->getJson("/v1/customers/{$id}", $headers)->assertJsonPath('balance', 700);
        $this->assertSame(['balance' => -500], Event::where('type', 'customer.updated')->latest('id')->first()->previous_attributes);

        $this->postJson("/v1/customers/{$id}/balance_transactions", ['amount' => 1, 'currency' => 'eur'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'currency_mismatch');
        $this->postJson("/v1/customers/{$id}/balance_transactions", ['amount' => 0, 'currency' => 'usd'], $headers)->assertStatus(400);
        $this->postJson("/v1/customers/{$id}/balance_transactions", ['amount' => 5, 'currency' => 'usd', 'type' => 'initial'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $this->postJson("/v1/customers/{$id}/balance_transactions/{$txn['id']}", ['description' => 'new', 'metadata' => ['c' => 'd']], $headers)
            ->assertOk()->assertJsonPath('description', 'new')->assertJsonPath('metadata', ['a' => 'b', 'c' => 'd'])->assertJsonPath('amount', 1200);

        $list = $this->getJson("/v1/customers/{$id}/balance_transactions?expand[]=data.customer", $headers)->assertOk();
        $this->assertSame([1200, -500], collect($list->json('data'))->pluck('amount')->all());
        $this->assertSame($id, $list->json('data.0.customer.id'));
        $this->assertSame('initial', $list->json('data.1.type'));

        $this->assertSame(700, Customer::find($id)->balance);
    }

    public function test_invoice_finalize_and_void_move_balance_through_the_ledger(): void
    {
        $customer = $this->makeCustomer();
        app(CustomerBalanceService::class)->apply($customer, -400, 'adjustment', 'usd');

        $subscription = $this->makeSubscription($customer);
        $invoice = Invoice::where('subscription_id', $subscription->id)->firstOrFail();

        $applied = $customer->balanceTransactions()->where('type', 'applied_to_invoice')->firstOrFail();
        $this->assertSame(400, $applied->amount);
        $this->assertSame($invoice->id, $applied->invoice_id);
        $this->assertSame(0, $customer->refresh()->balance);

        app(InvoiceService::class)->void($invoice->refresh());

        $this->assertSame(-400, $customer->refresh()->balance);
        $this->assertSame(-400, $customer->balanceTransactions()->where('type', 'unapplied_from_invoice')->firstOrFail()->amount);
    }

    public function test_search_and_restricted_key_scopes(): void
    {
        $headers = $this->apiHeaders();
        $this->makeCustomer(['name' => 'Alice Smith', 'email' => 'alice@acme.com', 'metadata' => ['plan' => 'pro']]);
        $this->makeCustomer(['name' => 'Bob Jones', 'email' => 'bob@acme.com']);

        $names = fn (string $q) => collect($this->getJson('/v1/customers/search?query='.urlencode($q), $headers)->assertOk()->assertJsonPath('object', 'search_result')->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Alice Smith'], $names("email:'ALICE@acme.com'"));
        $this->assertSame(['Alice Smith', 'Bob Jones'], $names("email~'acme'"));
        $this->assertSame(['Alice Smith'], $names("metadata['plan']:'pro' AND name~'smi'"));
        $this->assertSame(['Bob Jones'], $names("-name:'alice smith'"));
        $this->assertSame(['Alice Smith', 'Bob Jones'], $names("name:'Bob Jones' OR name:'Alice Smith'"));
        $this->assertSame(['Alice Smith', 'Bob Jones'], $names('created>0'));

        $this->getJson('/v1/customers/search?query='.urlencode("bogus:'x'"), $headers)->assertStatus(400)->assertJsonPath('error.param', 'query');
        $this->getJson('/v1/customers/search?query='.urlencode("name:'a' AND name:'b' OR name:'c'"), $headers)->assertStatus(400);

        $read = $this->restrictedHeaders(['customers' => 'read']);
        $this->getJson('/v1/customers', $read)->assertOk();
        $this->postJson('/v1/customers', [], $read)->assertStatus(403);
        $this->deleteJson('/v1/customers/'.Customer::first()->id, [], $read)->assertStatus(403);
    }
}
