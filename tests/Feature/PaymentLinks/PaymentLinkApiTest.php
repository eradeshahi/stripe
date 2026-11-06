<?php

namespace Tests\Feature\PaymentLinks;

use App\Models\Event;
use App\Models\PaymentLink;
use Tests\TestCase;

class PaymentLinkApiTest extends TestCase
{
    private function create(array $params = [], ?array $headers = null)
    {
        $price = $params['_price'] ?? $this->makePrice();
        unset($params['_price']);

        return $this->postJson('/v1/payment_links', $params + ['line_items' => [['price' => $price->id, 'quantity' => 2]]], $headers ?? $this->apiHeaders());
    }

    public function test_create_retrieve_list_update_and_line_items(): void
    {
        $price = $this->makePrice();
        $created = $this->create([
            '_price' => $price,
            'line_items' => [['price' => $price->id, 'quantity' => 2, 'adjustable_quantity' => ['enabled' => true, 'minimum' => 1, 'maximum' => 5]]],
            'allow_promotion_codes' => true,
            'customer_creation' => 'always',
            'subscription_data' => ['trial_period_days' => 7, 'description' => 'Pro', 'metadata' => ['plan' => 'pro']],
            'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'https://shop.example.com/thanks']],
            'metadata' => ['campaign' => 'spring'],
        ])->assertOk()
            ->assertJsonPath('object', 'payment_link')
            ->assertJsonPath('active', true)
            ->assertJsonPath('allow_promotion_codes', true)
            ->assertJsonPath('currency', 'usd')
            ->assertJsonPath('after_completion.type', 'redirect')
            ->assertJsonPath('after_completion.redirect.url', 'https://shop.example.com/thanks')
            ->assertJsonPath('subscription_data.trial_period_days', 7)
            ->assertJsonPath('subscription_data.metadata.plan', 'pro')
            ->assertJsonPath('metadata.campaign', 'spring')
            ->assertJsonMissingPath('line_items')
            ->json();

        $this->assertStringStartsWith('plink_', $created['id']);
        $this->assertMatchesRegularExpression('~^https?://[^/]+/l/[a-z0-9]{32}$~', $created['url']);

        $this->getJson("/v1/payment_links/{$created['id']}?expand[]=line_items", $this->apiHeaders())->assertOk()
            ->assertJsonPath('line_items.data.0.quantity', 2)
            ->assertJsonPath('line_items.data.0.adjustable_quantity.maximum', 5);
        $this->getJson("/v1/payment_links/{$created['id']}/line_items?expand[]=data.price", $this->apiHeaders())->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.object', 'item')
            ->assertJsonPath('data.0.amount_subtotal', 2000)
            ->assertJsonPath('data.0.description', 'Pro plan')
            ->assertJsonPath('data.0.price.id', $price->id);

        $this->create(['active' => false])->assertOk();
        $this->getJson('/v1/payment_links', $this->apiHeaders())->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/v1/payment_links?active=true&expand[]=data.line_items', $this->apiHeaders())->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $created['id'])
            ->assertJsonPath('data.0.line_items.data.0.price', $price->id);

        $itemId = $this->getJson("/v1/payment_links/{$created['id']}/line_items", $this->apiHeaders())->json('data.0.id');
        $this->postJson("/v1/payment_links/{$created['id']}", [
            'active' => 'false',
            'metadata' => ['campaign' => '', 'region' => 'eu'],
            'subscription_data' => ['trial_period_days' => '', 'metadata' => ['tier' => 'gold']],
            'line_items' => [['id' => $itemId, 'quantity' => 3]],
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('active', false)
            ->assertJsonPath('metadata.region', 'eu')
            ->assertJsonMissingPath('metadata.campaign')
            ->assertJsonPath('subscription_data.trial_period_days', null)
            ->assertJsonPath('subscription_data.description', 'Pro')
            ->assertJsonPath('subscription_data.metadata.plan', 'pro')
            ->assertJsonPath('subscription_data.metadata.tier', 'gold');
        $this->getJson("/v1/payment_links/{$created['id']}/line_items", $this->apiHeaders())->assertJsonPath('data.0.quantity', 3);

        // Nothing changes: no event.
        $this->postJson("/v1/payment_links/{$created['id']}", ['active' => false, 'metadata' => ['region' => 'eu'], 'line_items' => [['id' => $itemId, 'quantity' => 3]]], $this->apiHeaders())->assertOk();

        $this->assertSame(['payment_link.created', 'payment_link.created', 'payment_link.updated'], Event::query()->oldest('id')->pluck('type')->all());
        $previous = Event::query()->where('type', 'payment_link.updated')->sole()->previous_attributes;
        $this->assertTrue($previous['active']);
        $this->assertEquals(['campaign' => 'spring', 'region' => null], (array) $previous['metadata']);
    }

    public function test_validation_rejects_unusable_input(): void
    {
        $price = $this->makePrice();
        $oneTime = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null]);
        $eur = $this->makePrice(['currency' => 'eur']);
        $metered = $this->makePrice(['usage_type' => 'metered']);

        $this->create(['_price' => $oneTime])->assertStatus(400)->assertJsonPath('error.param', 'line_items');
        $this->create(['line_items' => [['price' => $price->id], ['price' => $eur->id]]])->assertStatus(400);
        $this->create(['line_items' => [['price' => $metered->id, 'quantity' => 1]]])->assertStatus(400);
        $this->create(['line_items' => [['price' => $metered->id, 'adjustable_quantity' => ['enabled' => true]]]])->assertStatus(400);
        $this->create(['line_items' => [['price' => 'price_nope']]])->assertJsonPath('error.code', 'resource_missing');
        $this->create(['line_items' => []])->assertStatus(400);
        $this->create(['line_items' => [['id' => 'li_x', 'quantity' => 1]]])->assertStatus(400)->assertJsonPath('error.param', 'line_items.0.price');
        $this->create(['after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'javascript:alert(1)']]])->assertStatus(400);
        $this->create(['after_completion' => ['type' => 'redirect']])->assertStatus(400);
        $this->create(['customer_creation' => 'sometimes'])->assertStatus(400);
        $this->create(['bogus' => 1])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
        $live = $this->inMode(true, fn () => $this->makePrice());
        $this->create(['_price' => $live, 'after_completion' => ['type' => 'redirect', 'redirect' => ['url' => 'http://shop.example.com/x']]], $this->apiHeaders(true))
            ->assertStatus(400)->assertJsonPath('error.param', 'after_completion[redirect][url]');

        $this->create(['line_items' => [['price' => $metered->id]]])->assertOk()->assertJsonPath('currency', 'usd');
        $this->assertSame(1, PaymentLink::query()->count());
    }

    public function test_adjustable_quantity_bounds(): void
    {
        $price = $this->makePrice();
        $line = fn (int $quantity, array $adjustable) => ['line_items' => [['price' => $price->id, 'quantity' => $quantity, 'adjustable_quantity' => $adjustable + ['enabled' => true]]]];

        $this->create($line(1, ['minimum' => 1, 'maximum' => 5]))->assertOk();
        $this->create($line(6, ['minimum' => 1, 'maximum' => 5]))->assertStatus(400);
        $this->create($line(1, ['minimum' => 2, 'maximum' => 5]))->assertStatus(400);
        $this->create($line(3, ['minimum' => 4, 'maximum' => 3]))->assertStatus(400);
        $this->create($line(1, ['maximum' => 1000]))->assertStatus(400);

        $link = $this->create($line(2, []))->assertOk()->assertJsonPath('after_completion.type', 'hosted_confirmation')->json();
        $items = $this->getJson("/v1/payment_links/{$link['id']}/line_items", $this->apiHeaders())->assertJsonPath('data.0.adjustable_quantity.minimum', 0)->assertJsonPath('data.0.adjustable_quantity.maximum', 99)->json('data');

        $this->postJson("/v1/payment_links/{$link['id']}", ['line_items' => [['id' => $items[0]['id'], 'quantity' => 100]]], $this->apiHeaders())->assertStatus(400);
        $this->postJson("/v1/payment_links/{$link['id']}", ['line_items' => [['id' => 'li_nope', 'quantity' => 1]]], $this->apiHeaders())->assertJsonPath('error.code', 'resource_missing');
    }

    public function test_keys_scopes_and_tenant_isolation(): void
    {
        $link = $this->create()->assertOk()->json();

        $read = $this->restrictedHeaders(['payment_links' => 'read']);
        $this->getJson("/v1/payment_links/{$link['id']}", $read)->assertOk();
        $this->create([], $read)->assertStatus(403);
        $this->getJson("/v1/payment_links/{$link['id']}", $this->restrictedHeaders(['customers' => 'read']))->assertStatus(403);

        $other = $this->createAccount('Other');
        $this->getJson("/v1/payment_links/{$link['id']}", $this->apiHeaders(false, $other))->assertNotFound();
        $this->getJson("/v1/payment_links/{$link['id']}", $this->apiHeaders(true))->assertNotFound();
        $this->getJson('/v1/payment_links', $this->apiHeaders(false, $other))->assertOk()->assertJsonCount(0, 'data');

        $foreignPrice = $this->inMode(false, fn () => $this->makePrice(), $other);
        $this->create(['_price' => $foreignPrice])->assertJsonPath('error.code', 'resource_missing');
    }
}
