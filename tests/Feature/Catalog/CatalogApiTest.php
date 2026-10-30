<?php

namespace Tests\Feature\Catalog;

use App\Models\Event;
use App\Models\Price;
use Tests\TestCase;

class CatalogApiTest extends TestCase
{
    public function test_product_with_default_price_emits_events_in_order(): void
    {
        $response = $this->postJson('/v1/products', [
            'name' => 'Pro plan',
            'statement_descriptor' => 'pro plan',
            'default_price_data' => ['currency' => 'USD', 'unit_amount' => 2900, 'recurring' => ['interval' => 'month']],
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('object', 'product')
            ->assertJsonPath('statement_descriptor', 'PRO PLAN');

        $priceId = $response->json('default_price');
        $this->assertStringStartsWith('price_', $priceId);

        $this->assertSame(
            ['product.created', 'price.created', 'product.updated'],
            Event::query()->orderBy('id')->pluck('type')->all(),
        );

        $this->getJson("/v1/products/{$response->json('id')}?expand[]=default_price", $this->apiHeaders())
            ->assertJsonPath('default_price.unit_amount', 2900)
            ->assertJsonPath('default_price.recurring.interval', 'month');
    }

    public function test_prices_are_immutable_and_the_default_price_cannot_be_archived(): void
    {
        $headers = $this->apiHeaders();
        $product = $this->postJson('/v1/products', [
            'name' => 'Seats', 'default_price_data' => ['currency' => 'usd', 'unit_amount' => 1000],
        ], $headers)->json();

        $this->postJson("/v1/prices/{$product['default_price']}", ['unit_amount' => 5], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');

        $this->postJson("/v1/prices/{$product['default_price']}", ['active' => false], $headers)->assertStatus(400);

        $other = $this->postJson('/v1/prices', ['currency' => 'usd', 'product' => $product['id'], 'unit_amount' => 2000], $headers)->json('id');
        $this->postJson("/v1/products/{$product['id']}", ['default_price' => $other], $headers)->assertOk();
        $this->postJson("/v1/prices/{$product['default_price']}", ['active' => 'false', 'nickname' => 'old'], $headers)
            ->assertOk()->assertJsonPath('active', false);

        $this->assertSame('price.updated', Event::query()->latest('id')->value('type'));
    }

    public function test_tiered_price_validation_and_expandable_tiers(): void
    {
        $headers = $this->apiHeaders();
        $product = $this->makeProduct()->id;
        $tiered = ['currency' => 'usd', 'product' => $product, 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated'];

        $this->postJson('/v1/prices', $tiered + ['tiers' => [['up_to' => 5, 'unit_amount' => 1]]], $headers)->assertStatus(400);
        $this->postJson('/v1/prices', $tiered + ['unit_amount' => 5, 'tiers' => [['up_to' => 'inf', 'unit_amount' => 1]]], $headers)->assertStatus(400);

        $id = $this->postJson('/v1/prices', $tiered + ['tiers' => [['up_to' => 5, 'flat_amount' => 100], ['up_to' => 'inf', 'unit_amount' => 10]]], $headers)
            ->assertOk()->assertJsonMissingPath('tiers')->assertJsonPath('unit_amount', null)->json('id');

        $this->getJson("/v1/prices/{$id}?expand[]=tiers", $headers)->assertJsonPath('tiers.1.up_to', 'inf');
    }

    public function test_lookup_key_is_unique_unless_transferred(): void
    {
        $headers = $this->apiHeaders();
        $product = $this->makeProduct()->id;
        $body = ['currency' => 'usd', 'product' => $product, 'unit_amount' => 100, 'lookup_key' => 'pro_monthly'];

        $old = $this->postJson('/v1/prices', $body, $headers)->assertOk()->json('id');
        $this->postJson('/v1/prices', $body, $headers)->assertStatus(400)->assertJsonPath('error.param', 'lookup_key');

        $new = $this->postJson('/v1/prices', $body + ['transfer_lookup_key' => 'true'], $headers)->assertOk()->json('id');

        $this->assertNull(Price::find($old)->lookup_key);
        $this->getJson('/v1/prices?lookup_keys[]=pro_monthly', $headers)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new);
    }

    public function test_product_delete_requires_no_prices_and_prices_stay_in_their_account(): void
    {
        $headers = $this->apiHeaders();
        $withPrice = $this->makePrice()->product_id;
        $empty = $this->postJson('/v1/products', ['id' => 'custom_prod', 'name' => 'Empty'], $headers)->assertOk()->json('id');

        $this->deleteJson("/v1/products/{$withPrice}", [], $headers)->assertStatus(400);
        $this->deleteJson("/v1/products/{$empty}", [], $headers)->assertOk()->assertJsonPath('deleted', true);
        $this->getJson("/v1/products/{$empty}", $headers)->assertStatus(404);

        $foreign = $this->inMode(false, fn () => $this->makeProduct()->id, $this->createAccount('Rival'));
        $this->postJson('/v1/prices', ['currency' => 'usd', 'product' => $foreign, 'unit_amount' => 1], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
    }

    public function test_tax_rates_keep_percentage_immutable_but_can_be_archived(): void
    {
        $headers = $this->apiHeaders();

        $id = $this->postJson('/v1/tax_rates', [
            'display_name' => 'VAT', 'percentage' => '9.975', 'inclusive' => 'false', 'jurisdiction' => 'FR',
        ], $headers)->assertOk()->assertJsonPath('percentage', 9.975)->assertJsonPath('inclusive', false)->json('id');

        $this->postJson("/v1/tax_rates/{$id}", ['percentage' => 20], $headers)->assertStatus(400);
        $this->postJson("/v1/tax_rates/{$id}", ['active' => false, 'metadata' => ['note' => 'old']], $headers)
            ->assertOk()->assertJsonPath('active', false);

        $this->getJson('/v1/tax_rates?active=false', $headers)->assertJsonCount(1, 'data');
        $this->assertSame(['tax_rate.created', 'tax_rate.updated'], Event::query()->orderBy('id')->pluck('type')->all());
    }
}
