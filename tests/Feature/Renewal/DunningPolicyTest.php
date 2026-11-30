<?php

namespace Tests\Feature\Renewal;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\FeatureService;
use App\Billing\Services\ProductFeatureService;
use App\Models\ActiveEntitlement;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class DunningPolicyTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-02 10:00:00');
        $this->travelTo($this->start);
    }

    private function at(string $offset): void
    {
        $this->travelTo($this->start->modify($offset));
        app(BillingEngine::class)->run();
    }

    private function policy(array $params): string
    {
        return $this->postJson('/v1/billing/dunning_policies', $params, $this->apiHeaders())->assertOk()->json('id');
    }

    /** An active charge_automatically subscription whose first invoice starts collection now. */
    private function subscribe(Customer $customer, array $params = [], ?string $price = null): Subscription
    {
        $id = $this->postJson('/v1/subscriptions', $params + [
            'customer' => $customer->id,
            'items' => [['price' => $price ?? $this->makePrice()->id]],
            'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders())->assertOk()->json('id');

        app(BillingEngine::class)->run();

        return Subscription::query()->findOrFail($id);
    }

    private function invoiceOf(Subscription $subscription): Invoice
    {
        return Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();
    }

    public function test_the_subscription_policy_wins_over_the_customer_policy_which_wins_over_the_account(): void
    {
        $enterprise = $this->policy([
            'name' => 'Enterprise', 'renewal_grace_hours' => 72, 'payment_request_interval_hours' => 24,
            'dunning_retry_days' => [7, 14, 21], 'dunning_max_days' => 30, 'final_action' => 'keep_past_due',
        ]);
        $strict = $this->policy(['name' => 'Self-serve', 'renewal_grace_hours' => 0, 'payment_request_interval_hours' => 1, 'dunning_retry_days' => [1], 'dunning_max_days' => 3]);

        $customer = $this->makeCustomer();
        $this->postJson("/v1/customers/{$customer->id}", ['dunning_policy' => $enterprise], $this->apiHeaders())
            ->assertOk()->assertJsonPath('dunning_policy', $enterprise);

        $viaCustomer = $this->subscribe($customer);
        $own = $this->subscribe($customer, ['dunning_policy' => $strict]);
        $account = $this->subscribe($this->makeCustomer());

        $this->assertTrue($this->invoiceOf($viaCustomer)->grace_ends_at->eq($this->start->addHours(72)));
        $this->assertSame($strict, $own->dunning_policy);
        $this->assertTrue($this->invoiceOf($own)->grace_ends_at->eq($this->start));
        $this->assertTrue($this->invoiceOf($account)->grace_ends_at->eq($this->start->addHours(24)));

        $request = Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $this->invoiceOf($viaCustomer)->id)->firstOrFail();
        $this->assertSame($enterprise, $request->data['payment_request']['dunning_policy']);

        $this->postJson("/v1/subscriptions/{$viaCustomer->id}", ['dunning_policy' => $enterprise], $this->apiHeaders())->assertOk();
        $update = Event::query()->where('type', 'customer.subscription.updated')->where('object_id', $viaCustomer->id)->latest('id')->firstOrFail();
        $this->assertSame(['dunning_policy' => null], $update->previous_attributes);

        // Account default: canceled after 14 days. Enterprise keeps it past_due through day 30; self-serve ended on day 3.
        $this->at('+20 days');
        $this->assertSame(SubscriptionStatus::Canceled, $account->refresh()->status);
        $this->assertSame(SubscriptionStatus::Canceled, $own->refresh()->status);
        $this->assertSame(SubscriptionStatus::PastDue, $viaCustomer->refresh()->status);
        $this->assertNull($this->invoiceOf($viaCustomer)->dunning_ended_at);

        $this->at('+34 days');
        $this->assertSame(SubscriptionStatus::PastDue, $viaCustomer->refresh()->status);
        $this->assertNotNull($this->invoiceOf($viaCustomer)->dunning_ended_at);
    }

    public function test_access_ends_at_the_cutoff_while_requests_go_on_and_a_payment_restores_it(): void
    {
        $this->postJson('/v1/billing_settings', ['access_cutoff_days' => 3], $this->apiHeaders())->assertOk()->assertJsonPath('access_cutoff_days', 3);

        $product = $this->makeProduct();
        app(ProductFeatureService::class)->attach($product, app(FeatureService::class)->create(['name' => 'API', 'lookup_key' => 'api'])->id);
        $customer = $this->makeCustomer();
        $subscription = $this->subscribe($customer, [], $this->makePrice(['product' => $product])->id);
        $invoice = $this->invoiceOf($subscription);
        $entitled = fn () => ActiveEntitlement::query()->where('customer_id', $customer->id)->count();

        $this->at('+2 days');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->assertSame(1, $entitled());

        $this->at('+4 days 1 hour');
        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->status);
        $this->assertTrue($subscription->access_suspended_at->eq($this->start->addDay()->addDays(3)));
        $this->assertSame(0, $entitled());

        $this->at('+6 days 1 hour');
        $last = Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)->latest('id')->firstOrFail();
        $this->assertSame('dunning', $last->data['payment_request']['phase']);
        $this->assertSame($this->start->addDays(4)->getTimestamp(), $last->data['payment_request']['access_cutoff_at']);

        $this->postJson("/v1/invoices/{$invoice->id}/pay", ['payment_reference' => 'bank-123'], $this->apiHeaders())->assertOk();
        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertNull($subscription->access_suspended_at);
        $this->assertSame(1, $entitled());

        $updates = Event::query()->where('type', 'customer.subscription.updated')->where('object_id', $subscription->id)->get();
        $this->assertTrue($updates->contains(fn (Event $e) => array_key_exists('access_suspended_at', $e->previous_attributes ?? [])));
    }

    public function test_policies_are_validated_and_cannot_be_deleted_while_assigned(): void
    {
        $this->postJson('/v1/billing/dunning_policies', ['name' => 'Bad', 'dunning_max_days' => 14, 'access_cutoff_days' => 14], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'access_cutoff_days');

        $id = $this->policy(['name' => 'Soft', 'access_cutoff_days' => 2]);
        $this->getJson("/v1/billing/dunning_policies/{$id}", $this->apiHeaders())
            ->assertOk()->assertJsonPath('dunning_max_days', 14)->assertJsonPath('access_cutoff_days', 2);

        $customer = $this->makeCustomer();
        $this->postJson("/v1/customers/{$customer->id}", ['dunning_policy' => $id], $this->apiHeaders())->assertOk();
        $this->deleteJson("/v1/billing/dunning_policies/{$id}", [], $this->apiHeaders())->assertStatus(409);

        $this->postJson("/v1/customers/{$customer->id}", ['dunning_policy' => ''], $this->apiHeaders())->assertOk()->assertJsonPath('dunning_policy', null);
        $this->deleteJson("/v1/billing/dunning_policies/{$id}", [], $this->apiHeaders())->assertOk()->assertJsonPath('deleted', true);

        $other = $this->inMode(false, fn () => $this->postJson('/v1/billing/dunning_policies', ['name' => 'Theirs'], $this->apiHeaders(account: $this->createAccount()))->json('id'));
        $this->postJson("/v1/customers/{$customer->id}", ['dunning_policy' => $other], $this->apiHeaders())->assertStatus(400);
    }
}
