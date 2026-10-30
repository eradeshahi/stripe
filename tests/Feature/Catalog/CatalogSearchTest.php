<?php

namespace Tests\Feature\Catalog;

use Tests\TestCase;

class CatalogSearchTest extends TestCase
{
    public function test_product_search_dsl_and_pagination(): void
    {
        $headers = $this->apiHeaders();
        $this->makeProduct(['name' => 'Pro plan', 'description' => 'Best', 'metadata' => ['tier' => 'gold']]);
        $this->makeProduct(['name' => 'Basic plan', 'description' => 'Starter', 'active' => false]);
        $this->makeProduct(['name' => 'Addon seats', 'description' => null]);

        $names = fn (string $q, string $extra = '') => collect($this->getJson('/v1/products/search?query='.urlencode($q).$extra, $headers)->assertOk()->assertJsonPath('object', 'search_result')->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Basic plan', 'Pro plan'], $names("name~'plan'"));
        $this->assertSame(['Pro plan'], $names("name~'plan' AND active:'true'"));
        $this->assertSame(['Pro plan'], $names("metadata['tier']:'GOLD'"));
        $this->assertSame(['Addon seats', 'Basic plan'], $names('-metadata[\'tier\']:\'gold\''));
        $this->assertSame(['Addon seats'], $names('description:null'));

        $page = $this->getJson('/v1/products/search?limit=1&query='.urlencode("name~'plan'"), $headers)->assertJsonPath('has_more', true);
        $this->assertCount(1, $page->json('data'));
        $this->assertNotNull($page->json('next_page'));

        $this->getJson('/v1/products/search?query='.urlencode("currency:'usd'"), $headers)->assertStatus(400)->assertJsonPath('error.param', 'query');
        $this->getJson('/v1/products/search?query='.urlencode("active:'maybe'"), $headers)->assertStatus(400);
        $this->getJson('/v1/products/search', $headers)->assertStatus(400);
    }

    public function test_price_search_filters_and_tenant_isolation(): void
    {
        $headers = $this->apiHeaders();
        $pro = $this->makeProduct();
        $monthly = $this->makePrice(['product' => $pro, 'lookup_key' => 'pro_monthly']);
        $this->makePrice(['product' => $pro, 'type' => 'one_time', 'recurring_interval' => null, 'currency' => 'eur', 'active' => false]);
        $this->inMode(false, fn () => $this->makePrice(['lookup_key' => 'pro_other']), $this->createAccount('Rival'));

        $ids = fn (string $q) => collect($this->getJson('/v1/prices/search?expand[]=product&query='.urlencode($q), $headers)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$monthly->id], $ids("lookup_key:'pro_monthly'"));
        $this->assertSame([$monthly->id], $ids("product:'{$pro->id}' AND type:'recurring' AND currency:'USD'"));
        $this->assertCount(2, $ids("product:'{$pro->id}'"));
        $this->assertSame([$monthly->id], $ids("lookup_key~'pro_' AND active:'true'"));
        $this->assertSame([], $ids("lookup_key:'pro_other'"));

        $this->getJson('/v1/prices/search?query='.urlencode("type:'weekly'"), $headers)->assertStatus(400);
        $this->getJson('/v1/prices/search?query='.urlencode("currency~'us'"), $headers)->assertStatus(400);

        $read = $this->restrictedHeaders(['products' => 'read']);
        $this->getJson('/v1/products/search?query='.urlencode("name~'plan'"), $read)->assertOk();
        $this->getJson('/v1/prices/search?query='.urlencode("active:'true'"), $read)->assertStatus(403);
    }
}
