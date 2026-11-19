<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\SubscriptionService;
use App\Models\BillingMeter;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLineItem;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Defects found by the pre-pilot review of the billing core, kept as regression tests. */
class EngineReviewProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->start = CarbonImmutable::parse('2027-01-01 00:00:00');
        $this->travelTo($this->start);
    }

    private function meter(string $name): BillingMeter
    {
        return BillingMeter::create(['display_name' => 'API', 'event_name' => $name, 'aggregation' => 'sum']);
    }

    private function send(BillingMeter $meter, Customer $customer, int $value, ?int $timestamp = null): void
    {
        $this->postJson('/v1/billing/meter_events', array_filter([
            'event_name' => $meter->event_name,
            'payload' => ['stripe_customer_id' => $customer->id, 'value' => (string) $value],
            'timestamp' => $timestamp,
        ]), $this->apiHeaders())->assertOk();
    }

    private function metered(BillingMeter $meter, int $unitAmount = 10): string
    {
        return $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id, 'unit_amount' => $unitAmount])->id;
    }

    /** Runs the engine at the renewal and again after the hour a metered renewal waits for late events. */
    private function renew(CarbonImmutable $periodEnd): void
    {
        $this->travelTo($periodEnd->addMinute());
        app(BillingEngine::class)->run();
        $this->travelTo($periodEnd->addMinutes(70));
        app(BillingEngine::class)->run();
    }

    /** @return list<int> */
    private function usageAmounts(): array
    {
        return InvoiceLineItem::query()->where('description', 'like', '%(usage)')->orderBy('id')->pluck('amount')->all();
    }

    public function test_a_first_invoice_settled_at_finalization_activates_the_subscription(): void
    {
        $free = $this->postJson('/v1/subscriptions', [
            'customer' => $this->makeCustomer()->id, 'items' => [['price' => $this->makePrice(['unit_amount' => 0])->id]],
        ], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'active')->json('id');

        $covered = app(SubscriptionService::class)->create(
            $this->makeCustomer(['email' => 'b@example.com', 'balance' => -5000, 'currency' => 'usd']),
            [['price' => $this->makePrice()->id]],
            [],
        );
        $this->assertSame([SubscriptionStatus::Active, InvoiceStatus::Paid], [$covered->status, $covered->latestInvoice->status]);

        $this->travelTo($this->start->addHours(24));
        app(BillingEngine::class)->run();
        $this->assertSame(SubscriptionStatus::Active, Subscription::query()->find($free)->status);
    }

    public function test_more_pending_items_than_an_invoice_holds_do_not_stop_the_renewal(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        app(InvoiceService::class)->recordPayment($subscription->latestInvoice, ['out_of_band' => true]);

        foreach (range(1, InvoiceService::MAX_LINES + 5) as $i) {
            InvoiceItem::create(['customer_id' => $customer->id, 'subscription_id' => $subscription->id, 'description' => "x{$i}", 'quantity' => 1, 'unit_amount' => 1, 'amount' => 1, 'currency' => 'usd']);
        }

        $this->travelTo($this->start->addMonth()->addMinutes(5));
        app(BillingEngine::class)->run();

        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->latest('id')->first();
        $this->assertTrue($subscription->fresh()->current_period_end->greaterThan($this->start->addMonth()));
        $this->assertSame(InvoiceService::MAX_LINES, $renewal->lines()->count());
        $this->assertSame(6, InvoiceItem::query()->whereNull('invoice_id')->count());
    }

    public function test_a_billing_threshold_is_compared_in_the_subscription_currency(): void
    {
        $meter = $this->meter('threshold');
        $price = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id, 'unit_amount' => 10, 'currency_options' => ['eur' => ['unit_amount' => 5000]]]);
        $customer = $this->makeCustomer();
        $this->makeSubscription($customer, [['price' => $price->id]], ['currency' => 'eur', 'billing_thresholds' => ['amount_gte' => 100000]]);

        $this->travelTo($this->start->addDay());
        $this->send($meter, $customer, 30);
        $this->travelTo($this->start->addDay()->addMinutes(2));
        app(BillingEngine::class)->run();

        $this->assertSame([150000], Invoice::query()->where('billing_reason', 'subscription_threshold')->pluck('total')->all());
    }

    public function test_a_threshold_invoice_bills_the_usage_of_every_item(): void
    {
        [$first, $second] = [$this->meter('first'), $this->meter('second')];
        $customer = $this->makeCustomer();
        $old = $this->metered($second);
        $subscription = $this->makeSubscription($customer, [['price' => $this->metered($first)], ['price' => $old]], ['billing_thresholds' => ['amount_gte' => 400]]);

        $this->travelTo($this->start->addDays(2));
        $this->send($first, $customer, 50);
        $this->travelTo($this->start->addDays(5));
        app(SubscriptionService::class)->update($subscription->refresh(), [
            'items' => [['id' => $subscription->items()->where('price_id', $old)->value('id'), 'deleted' => true], ['price' => $this->metered($second, 20)]],
            'proration_behavior' => 'none',
        ]);
        // The next event triggers the check; it bills the 50 units used before the other item was swapped.
        $this->travelTo($this->start->addDays(6));
        $this->send($first, $customer, 20);

        $this->assertSame(500, Invoice::query()->where('billing_reason', 'subscription_threshold')->sole()->total);
    }

    public function test_usage_one_subscription_billed_is_not_billed_again_by_the_next_one_on_the_meter(): void
    {
        $meter = $this->meter('shared');
        $customer = $this->makeCustomer();
        $first = $this->makeSubscription($customer, [['price' => $this->metered($meter)]]);
        $this->travelTo($this->start->addDays(15));
        $this->makeSubscription($customer, [['price' => $this->metered($meter)]]);
        $this->travelTo($this->start->addDays(20));
        $this->send($meter, $customer, 100);

        $this->renew($this->start->addMonth());
        app(SubscriptionService::class)->cancel($first->refresh());
        $this->renew($this->start->addDays(15)->addMonth());

        $this->assertSame([1000], $this->usageAmounts());
    }

    public function test_a_deferred_renewal_keeps_the_price_it_was_drafted_with(): void
    {
        $meter = $this->meter('reprice');
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, [['price' => $this->metered($meter)]]);
        $this->travelTo($this->start->addDays(5));
        $this->send($meter, $customer, 100);

        $this->travelTo($this->start->addMonth()->addMinute());
        app(BillingEngine::class)->run();
        $this->travelTo($this->start->addMonth()->addMinutes(30));
        app(SubscriptionService::class)->update($subscription->refresh(), [
            'items' => [['id' => $subscription->items()->value('id'), 'price' => $this->metered($meter, 50)]], 'proration_behavior' => 'none',
        ]);
        $this->travelTo($this->start->addMonth()->addMinutes(70));
        app(BillingEngine::class)->run();

        $this->assertSame([1000], $this->usageAmounts());
    }

    public function test_a_subscription_ending_during_the_deferral_still_issues_its_renewal_invoice(): void
    {
        $meter = $this->meter('ending');
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, [['price' => $this->metered($meter)]], [
            'cancel_at' => $this->start->addMonth()->addMinutes(30)->getTimestamp(),
        ]);
        $this->travelTo($this->start->addDays(5));
        $this->send($meter, $customer, 100);

        $this->travelTo($this->start->addMonth()->addMinute());
        app(BillingEngine::class)->run();
        $this->travelTo($this->start->addMonth()->addMinutes(31));
        app(BillingEngine::class)->run();

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->fresh()->status);
        $this->assertSame(0, Invoice::query()->where('subscription_id', $subscription->id)->where('status', InvoiceStatus::Draft)->count());
        $this->assertSame([1000], $this->usageAmounts());
    }

    public function test_an_anchor_reset_does_not_bill_an_event_stamped_after_it_twice(): void
    {
        $meter = $this->meter('reset');
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer, [['price' => $this->metered($meter)]]);
        $at = $this->start->addDays(10);
        $this->travelTo($at);
        $this->send($meter, $customer, 100, $at->addSeconds(120)->getTimestamp());

        app(SubscriptionService::class)->update($subscription->refresh(), ['billing_cycle_anchor' => 'now', 'proration_behavior' => 'none']);
        $this->renew($at->addMonth());

        $this->assertSame([1000], $this->usageAmounts());
    }
}
