<?php

namespace Tests\Feature\Entitlements;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\EntitlementService;
use App\Billing\Services\FeatureService;
use App\Billing\Services\ProductFeatureService;
use App\Models\ActiveEntitlement;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Feature;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActiveEntitlementTest extends TestCase
{
    private const SUMMARY = 'entitlements.active_entitlement_summary.updated';

    private function feature(string $key): Feature
    {
        return app(FeatureService::class)->create(['name' => ucfirst($key), 'lookup_key' => $key]);
    }

    /** @param  list<Feature>  $features */
    private function plan(array $features): Price
    {
        $product = $this->makeProduct();

        foreach ($features as $feature) {
            app(ProductFeatureService::class)->attach($product, $feature->id);
        }

        return $this->makePrice(['product' => $product]);
    }

    /** @return list<string> */
    private function keys(Customer $customer): array
    {
        $data = $this->getJson('/v1/entitlements/active_entitlements?customer='.$customer->id, $this->apiHeaders())->assertOk()->json('data');

        $keys = array_column($data, 'lookup_key');
        sort($keys);

        return $keys;
    }

    private function summaries(): Collection
    {
        return Event::query()->where('type', self::SUMMARY)->orderBy('id')->get();
    }

    public function test_active_entitlements_follow_the_subscription_products(): void
    {
        [$sso, $audit, $api] = [$this->feature('sso'), $this->feature('audit'), $this->feature('api')];
        $customer = $this->makeCustomer();

        $this->assertSame([], $this->keys($customer));

        $subscription = $this->makeSubscription($customer, $this->plan([$sso, $audit]));
        $this->assertSame(['audit', 'sso'], $this->keys($customer));

        $list = $this->getJson('/v1/entitlements/active_entitlements?customer='.$customer->id.'&expand[]=data.feature', $this->apiHeaders())->assertOk();
        $list->assertJsonPath('object', 'list')->assertJsonPath('has_more', false)->assertJsonPath('data.0.object', 'entitlements.active_entitlement');
        $this->assertSame('entitlements.feature', $list->json('data.0.feature.object'));

        $first = $list->json('data.0');
        $this->assertStringStartsWith('ent_', $first['id']);
        $this->getJson('/v1/entitlements/active_entitlements/'.$first['id'], $this->apiHeaders())->assertOk()
            ->assertJsonPath('feature', $first['feature']['id'])->assertJsonPath('lookup_key', $first['lookup_key']);
        $this->getJson('/v1/entitlements/active_entitlements/'.$first['id'].'?expand[]=feature', $this->apiHeaders())->assertOk()->assertJsonPath('feature.id', $first['feature']['id']);

        // A second subscription with an overlapping feature adds only the new one; ids stay stable.
        $this->makeSubscription($customer, $this->plan([$audit, $api]));
        $this->assertSame(['api', 'audit', 'sso'], $this->keys($customer));
        $this->assertSame(3, ActiveEntitlement::query()->where('customer_id', $customer->id)->count());
        $this->getJson('/v1/entitlements/active_entitlements/'.$first['id'], $this->apiHeaders())->assertOk();

        // Canceling one subscription keeps what the other still grants.
        $this->deleteJson('/v1/subscriptions/'.$subscription->id, [], $this->apiHeaders())->assertOk();
        $this->assertSame(['api', 'audit'], $this->keys($customer));
    }

    public function test_list_requires_a_visible_customer(): void
    {
        $h = $this->apiHeaders();

        $this->getJson('/v1/entitlements/active_entitlements', $h)->assertStatus(400)->assertJsonPath('error.code', 'parameter_missing');
        $this->getJson('/v1/entitlements/active_entitlements?customer=cus_nope', $h)->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
        $this->getJson('/v1/entitlements/active_entitlements/ent_nope', $h)->assertStatus(404);

        $foreign = $this->inMode(false, fn () => $this->makeCustomer(), $this->createAccount('Other Co'));
        $this->getJson('/v1/entitlements/active_entitlements?customer='.$foreign->id, $h)->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
    }

    #[DataProvider('statuses')]
    public function test_only_access_statuses_keep_entitlements(SubscriptionStatus $status, bool $entitled): void
    {
        $sso = $this->feature('sso');
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $this->plan([$sso]));
        $this->assertSame(['sso'], $this->keys($customer));

        $subscription->update(['status' => $status]);

        $this->assertSame($entitled ? ['sso'] : [], $this->keys($customer));
    }

    public static function statuses(): array
    {
        return [
            'trialing' => [SubscriptionStatus::Trialing, true],
            'past_due' => [SubscriptionStatus::PastDue, true],
            'unpaid' => [SubscriptionStatus::Unpaid, false],
            'paused' => [SubscriptionStatus::Paused, false],
            'canceled' => [SubscriptionStatus::Canceled, false],
            'incomplete' => [SubscriptionStatus::Incomplete, false],
        ];
    }

    public function test_changing_the_price_of_an_item_moves_the_entitlements(): void
    {
        $customer = $this->makeCustomer();
        $basic = $this->plan([$this->feature('basic')]);
        $pro = $this->plan([$this->feature('pro')]);
        $subscription = $this->makeSubscription($customer, $basic);
        $this->assertSame(['basic'], $this->keys($customer));

        $item = $subscription->items()->first();
        $this->postJson('/v1/subscriptions/'.$subscription->id, ['items' => [['id' => $item->id, 'price' => $pro->id]], 'proration_behavior' => 'none'], $this->apiHeaders())->assertOk();

        $this->assertSame(['pro'], $this->keys($customer));
        $this->assertCount(2, $this->summaries());
    }

    public function test_attaching_detaching_and_archiving_features_updates_current_holders(): void
    {
        $h = $this->apiHeaders();
        $sso = $this->feature('sso');
        $audit = $this->feature('audit');
        $price = $this->plan([$sso]);
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer, $price);
        $this->assertSame(['sso'], $this->keys($customer));

        $link = $this->postJson("/v1/products/{$price->product_id}/features", ['entitlement_feature' => $audit->id], $h)->assertOk()->json('id');
        $this->assertSame(['audit', 'sso'], $this->keys($customer));

        $this->deleteJson("/v1/products/{$price->product_id}/features/{$link}", [], $h)->assertOk();
        $this->assertSame(['sso'], $this->keys($customer));

        $this->postJson("/v1/entitlements/features/{$sso->id}", ['active' => false], $h)->assertOk();
        $this->assertSame([], $this->keys($customer));

        $this->postJson("/v1/entitlements/features/{$sso->id}", ['active' => true], $h)->assertOk();
        $this->assertSame(['sso'], $this->keys($customer));
        $this->assertCount(5, $this->summaries());
    }

    public function test_summary_event_is_emitted_only_when_the_set_changes(): void
    {
        $sso = $this->feature('sso');
        $customer = $this->makeCustomer();
        $price = $this->plan([$sso]);

        $subscription = $this->makeSubscription($customer, $price);
        $this->assertCount(1, $this->summaries());

        // Moves that keep the set (active -> past_due, renewals, metadata) emit nothing.
        $subscription->update(['status' => SubscriptionStatus::PastDue]);
        $subscription->update(['metadata' => ['a' => 'b']]);
        $this->assertCount(1, $this->summaries());

        $subscription->update(['status' => SubscriptionStatus::Unpaid]);
        $events = $this->summaries();
        $this->assertCount(2, $events);

        $created = $events[0]->payload();
        $this->assertSame(self::SUMMARY, $created['type']);
        $this->assertSame('entitlements.active_entitlement_summary', $created['data']['object']->object);
        $this->assertSame($customer->id, $created['data']['object']->customer);
        $this->assertSame(['sso'], array_column($created['data']['object']->entitlements->data, 'lookup_key'));
        $this->assertSame([], $created['data']['previous_attributes']->entitlements->data);
        $this->assertSame($customer->id, $events[0]->object_id);

        $revoked = $events[1]->payload();
        $this->assertSame([], $revoked['data']['object']->entitlements->data);
        $this->assertSame(['sso'], array_column($revoked['data']['previous_attributes']->entitlements->data, 'lookup_key'));

        // The event is listed through the events API and reaches endpoints subscribed to the family.
        $this->getJson('/v1/events?type='.self::SUMMARY, $this->apiHeaders())->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_subscription_with_several_items_emits_one_summary(): void
    {
        $customer = $this->makeCustomer();
        $basic = $this->plan([$this->feature('sso')]);
        $addon = $this->plan([$this->feature('audit')]);

        $this->makeSubscription($customer, [['price' => $basic->id, 'quantity' => 1], ['price' => $addon->id, 'quantity' => 1]]);

        $this->assertSame(['audit', 'sso'], $this->keys($customer));
        $this->assertCount(1, $this->summaries());
        $this->assertSame(['audit', 'sso'], array_column($this->summaries()->first()->payload()['data']['object']->entitlements->data, 'lookup_key'));
    }

    public function test_summary_events_reach_subscribed_webhook_endpoints(): void
    {
        $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.example.com/e', 'enabled_events' => ['entitlements.*']], $this->apiHeaders())->assertOk();
        $this->assertSame(1, WebhookEndpoint::query()->count());

        $this->makeSubscription($this->makeCustomer(), $this->plan([$this->feature('sso')]));

        $this->assertSame(1, $this->summaries()->first()->pending_webhooks);
    }

    public function test_entitlements_are_per_customer_account_and_mode(): void
    {
        $sso = $this->feature('sso');
        $price = $this->plan([$sso]);
        $one = $this->makeCustomer();
        $two = $this->makeCustomer(['email' => 'two@example.com']);
        $this->makeSubscription($one, $price);

        $this->assertSame(['sso'], $this->keys($one));
        $this->assertSame([], $this->keys($two));

        // Ids of this account resolve nowhere else.
        $other = $this->createAccount('Other Co');
        $entitlement = ActiveEntitlement::query()->value('id');
        $link = $this->getJson("/v1/products/{$price->product_id}/features", $this->apiHeaders())->json('data.0.id');
        $this->getJson("/v1/entitlements/active_entitlements/{$entitlement}", $this->apiHeaders(account: $other))->assertStatus(404);
        $this->getJson("/v1/entitlements/active_entitlements/{$entitlement}", $this->apiHeaders(livemode: true))->assertStatus(404);
        $this->getJson("/v1/products/{$price->product_id}/features/{$link}", $this->apiHeaders(account: $other))->assertStatus(404);
        $this->deleteJson("/v1/products/{$price->product_id}/features/{$link}", [], $this->apiHeaders(account: $other))->assertStatus(404);
        $this->getJson("/v1/entitlements/active_entitlements?customer={$one->id}", $this->apiHeaders(livemode: true))->assertStatus(400);

        // Live mode and other accounts neither see nor receive it.
        $this->assertSame(0, $this->inMode(true, fn () => ActiveEntitlement::query()->count()));
        $this->assertSame(0, $this->inMode(false, fn () => ActiveEntitlement::query()->count(), $this->createAccount('Other Co')));
    }

    public function test_the_engine_revokes_access_when_a_subscription_ends_at_period_end(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, $this->plan([$this->feature('sso')]), ['cancel_at_period_end' => true]);
        $this->assertSame(['sso'], $this->keys($customer));

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
        $this->assertSame([], $this->keys($customer));
        $this->assertCount(2, $this->summaries());
    }

    public function test_deleting_a_customer_revokes_their_entitlements(): void
    {
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer, $this->plan([$this->feature('sso')]));

        $this->deleteJson('/v1/customers/'.$customer->id, [], $this->apiHeaders())->assertOk();

        $this->assertSame(0, ActiveEntitlement::query()->count());
        $last = $this->summaries()->last()->payload();
        $this->assertSame([], $last['data']['object']->entitlements->data);
    }

    public function test_the_sync_command_backfills_missing_entitlements(): void
    {
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer, $this->plan([$this->feature('sso')]));
        ActiveEntitlement::query()->delete();
        Event::query()->where('type', self::SUMMARY)->delete();

        $this->artisan('billing:sync-entitlements', ['--silent-events' => true])->assertExitCode(0);

        $this->assertSame(['sso'], $this->keys($customer));
        $this->assertCount(0, $this->summaries());
        $this->assertFalse(app(EntitlementService::class)->sync($customer));

        // A stale row of a customer without subscriptions is repaired too, with its event.
        $stale = $this->makeCustomer(['email' => 'stale@example.com']);
        ActiveEntitlement::create(['customer_id' => $stale->id, 'feature_id' => Feature::query()->value('id')]);

        $this->artisan('billing:sync-entitlements')->expectsOutputToContain('1 customer(s)')->assertExitCode(0);
        $this->assertSame([], $this->keys($stale));
        $this->assertCount(1, $this->summaries());

        $this->artisan('billing:sync-entitlements', ['--account' => 'acct_nope'])->assertExitCode(1);
    }
}
