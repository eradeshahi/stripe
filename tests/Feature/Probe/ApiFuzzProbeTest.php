<?php

namespace Tests\Feature\Probe;

use App\Models\Customer;
use Tests\TestCase;

class ApiFuzzProbeTest extends TestCase
{
    public function test_overflowing_created_filter_is_a_400_not_a_500(): void
    {
        $this->getJson('/v1/customers?created=99999999999999999999', $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'created');
    }

    public function test_overflowing_cancel_at_timestamp_is_a_400_not_a_500(): void
    {
        $price = $this->makePrice();

        $this->postJson('/v1/subscriptions', [
            'customer' => $this->makeCustomer()->id,
            'items' => [['price' => $price->id]],
            'cancel_at' => '99999999999999999999',
        ], $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'cancel_at');
    }

    public function test_nineteen_digit_billing_cycle_anchor_is_a_400_not_a_500(): void
    {
        $this->postJson('/v1/subscriptions', [
            'customer' => $this->makeCustomer()->id,
            'items' => [['price' => $this->makePrice()->id]],
            'billing_cycle_anchor' => 9223372036854775807,
        ], $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'billing_cycle_anchor');
    }

    public function test_array_email_filter_on_customer_list_is_a_400_not_a_500(): void
    {
        $this->getJson('/v1/customers?email[]=a@example.com', $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'invalid_request_error');
    }

    public function test_invalid_utf8_input_is_a_400_not_a_500(): void
    {
        $this->post('/v1/customers', ['metadata' => ['a' => "\xff\xfe"]], $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'invalid_request_error');

        $this->getJson('/v1/customers?expand[]='.urlencode("\xff"), $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'expand');
    }

    public function test_metadata_update_cannot_grow_past_fifty_keys(): void
    {
        $headers = $this->apiHeaders();
        $metadata = collect(range(1, 50))->mapWithKeys(fn ($i) => ["k{$i}" => 'v'])->all();
        $id = $this->postJson('/v1/customers', ['metadata' => $metadata], $headers)->assertOk()->json('id');

        $this->postJson("/v1/customers/{$id}", ['metadata' => ['extra' => '1']], $headers)
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'metadata');
    }

    public function test_malformed_json_body_is_rejected_instead_of_treated_as_empty(): void
    {
        $this->call('POST', '/v1/customers', [], [], [], $this->transformHeadersToServerVars($this->apiHeaders() + [
            'Content-Type' => 'application/json',
        ]), '{"name": "Bob", "email": "bob@example.com"')
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'invalid_request_error');

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_portal_configuration_with_only_unknown_features_is_a_400_not_a_500(): void
    {
        $this->postJson('/v1/billing_portal/configurations', ['features' => ['bogus' => ['enabled' => true]]], $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.type', 'invalid_request_error');
    }

    public function test_product_list_is_newest_first_with_custom_ids(): void
    {
        $headers = $this->apiHeaders();
        $this->postJson('/v1/products', ['name' => 'Old', 'id' => 'zzz_old'], $headers)->assertOk();
        $this->travel(5)->seconds();
        $this->postJson('/v1/products', ['name' => 'New', 'id' => 'aaa_new'], $headers)->assertOk();

        $ids = collect($this->getJson('/v1/products', $headers)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame(['aaa_new', 'zzz_old'], $ids);
    }

    public function test_custom_product_id_taken_in_other_mode_is_not_silently_replaced(): void
    {
        $this->postJson('/v1/products', ['name' => 'Live', 'id' => 'shared_id'], $this->apiHeaders(livemode: true))->assertOk();

        $response = $this->postJson('/v1/products', ['name' => 'Test', 'id' => 'shared_id'], $this->apiHeaders());

        if ($response->isSuccessful()) {
            $response->assertJsonPath('id', 'shared_id');
        } else {
            $response->assertJsonPath('error.param', 'id');
        }
    }

    public function test_cursor_of_another_object_type_is_rejected(): void
    {
        $customer = $this->makeCustomer();

        $this->getJson("/v1/invoices?starting_after={$customer->id}", $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'starting_after');
    }
}
