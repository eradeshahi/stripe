<?php

namespace Tests\Feature\Entitlements;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\ProductFeatureService;
use App\Models\ProductFeature;
use Tests\TestCase;

class FeatureApiTest extends TestCase
{
    public function test_feature_lifecycle(): void
    {
        $h = $this->apiHeaders();

        $created = $this->postJson('/v1/entitlements/features', [
            'name' => 'Advanced analytics', 'lookup_key' => 'advanced-analytics', 'metadata' => ['tier' => 'pro'],
        ], $h)->assertOk()->assertJson([
            'object' => 'entitlements.feature', 'name' => 'Advanced analytics', 'lookup_key' => 'advanced-analytics',
            'active' => true, 'livemode' => false, 'metadata' => ['tier' => 'pro'],
        ]);
        $id = $created->json('id');
        $this->assertStringStartsWith('feat_', $id);

        $this->postJson('/v1/entitlements/features', ['name' => 'Other', 'lookup_key' => 'advanced-analytics'], $h)
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_already_exists')->assertJsonPath('error.param', 'lookup_key');
        $this->postJson('/v1/entitlements/features', ['name' => 'No key'], $h)
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_missing');

        $this->postJson("/v1/entitlements/features/{$id}", ['lookup_key' => 'renamed'], $h)
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
        $this->postJson("/v1/entitlements/features/{$id}", ['name' => 'Analytics+', 'metadata' => ['tier' => '', 'beta' => 'yes']], $h)
            ->assertOk()->assertJson(['name' => 'Analytics+', 'lookup_key' => 'advanced-analytics', 'metadata' => ['beta' => 'yes']]);

        $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $h)->assertOk();
        $this->postJson("/v1/entitlements/features/{$id}", ['active' => 'false'], $h)->assertOk()->assertJsonPath('active', false);

        $this->getJson("/v1/entitlements/features/{$id}", $h)->assertOk()->assertJsonPath('active', false);
        $this->getJson('/v1/entitlements/features', $h)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('object', 'list');
        $this->getJson('/v1/entitlements/features?archived=true', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/v1/entitlements/features?archived=false', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.lookup_key', 'sso');
        $this->getJson('/v1/entitlements/features?lookup_key=sso&limit=1', $h)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_features_are_isolated_by_account_and_mode(): void
    {
        $id = $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $this->apiHeaders())->json('id');

        $other = $this->createAccount('Other Co');
        $this->getJson("/v1/entitlements/features/{$id}", $this->apiHeaders(account: $other))->assertStatus(404);
        $this->getJson("/v1/entitlements/features/{$id}", $this->apiHeaders(livemode: true))->assertStatus(404);

        // The same lookup key is free in another account and in live mode.
        $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $this->apiHeaders(account: $other))->assertOk();
        $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $this->apiHeaders(livemode: true))->assertOk()->assertJsonPath('livemode', true);
    }

    public function test_restricted_keys_need_the_entitlements_scope(): void
    {
        $read = $this->restrictedHeaders(['entitlements' => 'read']);
        $write = $this->restrictedHeaders(['entitlements' => 'write']);
        $products = $this->restrictedHeaders(['products' => 'write']);

        $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $read)->assertStatus(403);
        $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $products)->assertStatus(403);
        $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $write)->assertOk();
        $this->getJson('/v1/entitlements/features', $read)->assertOk();
        $this->getJson('/v1/entitlements/features', $products)->assertStatus(403);
        $this->getJson('/v1/entitlements/active_entitlements?customer='.$this->makeCustomer()->id, $products)->assertStatus(403);

        // Product features belong to the entitlements scope, not products.
        $product = $this->makeProduct();
        $feature = $this->postJson('/v1/entitlements/features', ['name' => 'Audit', 'lookup_key' => 'audit'], $write)->json('id');
        $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $feature], $products)->assertStatus(403);
        $this->getJson("/v1/products/{$product->id}/features", $products)->assertStatus(403);
        $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $feature], $read)->assertStatus(403);
        $link = $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $feature], $write)->assertOk()->json('id');
        $this->getJson("/v1/products/{$product->id}/features", $read)->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/v1/products/{$product->id}/features/{$link}", [], $read)->assertStatus(403);
    }

    public function test_product_features_attach_list_and_detach(): void
    {
        $h = $this->apiHeaders();
        $product = $this->makeProduct();
        $sso = $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $h)->json('id');
        $audit = $this->postJson('/v1/entitlements/features', ['name' => 'Audit log', 'lookup_key' => 'audit'], $h)->json('id');

        $link = $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $sso], $h)->assertOk()
            ->assertJson(['object' => 'product_feature', 'livemode' => false, 'entitlement_feature' => ['id' => $sso, 'lookup_key' => 'sso']]);
        $linkId = $link->json('id');
        $this->assertStringStartsWith('prodft_', $linkId);
        $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $audit], $h)->assertOk();

        $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $sso], $h)
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_already_exists');
        $this->postJson("/v1/products/{$product->id}/features", [], $h)->assertStatus(400)->assertJsonPath('error.code', 'parameter_missing');
        $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => 'feat_nope'], $h)
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'entitlement_feature');

        $this->getJson("/v1/products/{$product->id}/features", $h)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/v1/products/{$product->id}/features?limit=1", $h)->assertOk()->assertJsonPath('has_more', true);
        $this->getJson("/v1/products/{$product->id}/features/{$linkId}", $h)->assertOk()->assertJsonPath('entitlement_feature.id', $sso);
        $this->getJson("/v1/products/{$this->makeProduct()->id}/features/{$linkId}", $h)->assertStatus(404);

        $this->deleteJson("/v1/products/{$product->id}/features/{$linkId}", [], $h)
            ->assertOk()->assertJson(['id' => $linkId, 'object' => 'product_feature', 'deleted' => true]);
        $this->getJson("/v1/products/{$product->id}/features", $h)->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/v1/products/{$product->id}/features/{$linkId}", [], $h)->assertStatus(404);

        // A detach racing another one finds the link gone instead of deleting it twice.
        $stale = ProductFeature::query()->firstOrFail();
        app(ProductFeatureService::class)->detach($stale);
        try {
            app(ProductFeatureService::class)->detach($stale);
            $this->fail('The second detach must be refused.');
        } catch (BillingException $e) {
            $this->assertSame(404, $e->status);
        }
        $this->postJson("/v1/products/{$product->id}/features", ['entitlement_feature' => $audit], $h)->assertOk();

        $this->postJson("/v1/entitlements/features/{$audit}", ['active' => false], $h)->assertOk();
        $this->postJson("/v1/products/{$this->makeProduct()->id}/features", ['entitlement_feature' => $audit], $h)
            ->assertStatus(400)->assertJsonPath('error.param', 'entitlement_feature');
    }

    public function test_a_feature_of_another_account_cannot_be_attached(): void
    {
        $foreign = $this->postJson('/v1/entitlements/features', ['name' => 'SSO', 'lookup_key' => 'sso'], $this->apiHeaders(account: $this->createAccount('Other Co')))->json('id');

        $this->postJson("/v1/products/{$this->makeProduct()->id}/features", ['entitlement_feature' => $foreign], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
    }
}
