<?php

namespace Tests\Feature\Credits;

use App\Billing\Services\BillingEngine;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use Tests\TestCase;

class BillingThresholdsTest extends TestCase
{
    use MeteredSetup;

    /** @return list<Invoice> */
    private function thresholdInvoices(Subscription $subscription): array
    {
        return Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_threshold')->oldest('id')->get()->all();
    }

    private function pay(Invoice $invoice): void
    {
        $this->postJson("/v1/invoices/{$invoice->id}/pay", ['paid_out_of_band' => true], $this->apiHeaders())->assertOk();
    }

    public function test_usage_is_invoiced_mid_period_once_the_threshold_is_reached_and_not_billed_again_at_period_end(): void
    {
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $this->meter()->id, 'unit_amount' => 10]);

        $id = $this->postJson('/v1/subscriptions', [
            'customer' => $customer->id, 'items' => [['price' => $price->id]], 'collection_method' => 'send_invoice', 'days_until_due' => 7,
            'payment_behavior' => 'allow_incomplete', 'billing_thresholds' => ['amount_gte' => 5000, 'reset_billing_cycle_anchor' => 'false'],
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('billing_thresholds', ['amount_gte' => 5000, 'reset_billing_cycle_anchor' => false])->json('id');
        $subscription = Subscription::findOrFail($id);
        $periodEnd = $subscription->current_period_end;

        // Event timestamps have second resolution, so a check counts usage up to the previous second.
        $this->sendUsage($customer, 300); // 3000, below the threshold
        $this->assertSame([], $this->thresholdInvoices($subscription));

        $this->travel(2)->seconds();
        $this->sendUsage($customer, 250); // 5500 accrued, but the newest second is not counted yet
        $this->assertSame([], $this->thresholdInvoices($subscription));

        $this->travel(2)->seconds();
        $this->sendUsage($customer, 1); // this event's ingestion sees 5500
        [$invoice] = $this->thresholdInvoices($subscription);
        $this->assertSame([5500, 5500, 'open'], [$invoice->total, $invoice->amount_due, $invoice->status->value]);
        $this->assertSame(550, $invoice->lines()->sole()->quantity);
        $this->assertEquals($subscription->current_period_start, $invoice->period_start);
        $this->assertSame($invoice->id, $subscription->fresh()->latest_invoice_id);
        $this->assertEquals($periodEnd, $subscription->fresh()->current_period_end);
        $this->assertContains('invoice.finalized', Event::query()->pluck('type')->all());
        $this->assertSame($invoice->id, Event::query()->where('type', 'customer.subscription.updated')->latest('id')->first()->data['latest_invoice']);

        $this->sendUsage($customer, 100); // same second as the unit above: kept for the next invoice, not swallowed
        $this->assertCount(1, $this->thresholdInvoices($subscription));

        $this->pay($invoice); // unpaid invoices would put the renewal into dunning
        $renewal = $this->renew($subscription);
        $this->assertSame([1010, 101], [$renewal->total, $renewal->lines()->sole()->quantity]);
    }

    public function test_reset_billing_cycle_anchor_restarts_the_period_credits_the_old_one_and_bills_the_new_one_in_advance(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->meteredSubscription($customer, withLicensed: true, options: ['billing_thresholds' => ['amount_gte' => 1000, 'reset_billing_cycle_anchor' => true]]);
        $oldEnd = $subscription->current_period_end;
        $invoices = Invoice::query()->count();

        $this->travel(3)->days();
        $this->sendUsage($customer, 120); // 1200
        $this->travel(2)->seconds();
        app(BillingEngine::class)->run();

        [$invoice] = $this->thresholdInvoices($subscription);
        $subscription->refresh();

        // 1200 of usage, the licensed item for the new period, and a credit for the unused rest of the old one
        $credit = $invoice->lines()->where('proration', true)->sole();
        $this->assertTrue($credit->amount < -1700 && $credit->amount > -2000);
        $this->assertSame([3200 + $credit->amount, $invoices + 1], [$invoice->total, Invoice::query()->count()]);
        $this->assertEquals(now()->startOfSecond(), $subscription->current_period_start);
        $this->assertEquals($subscription->current_period_start, $subscription->billing_cycle_anchor);
        $this->assertEquals($invoice->period_end, $subscription->current_period_end);
        $this->assertTrue($subscription->current_period_end->greaterThan($oldEnd));

        // the old period end passes without a renewal, and usage counts afresh in the new period
        $this->pay($invoice);
        $this->travelTo($oldEnd->addDay());
        app(BillingEngine::class)->run();
        $this->sendUsage($customer, 50); // 500
        $this->assertSame($invoices + 1, Invoice::query()->count());

        $this->sendUsage($customer, 60); // 1100 in the new period
        $this->travel(2)->seconds();
        app(BillingEngine::class)->run();
        $this->assertCount(2, $this->thresholdInvoices($subscription));
    }

    public function test_engine_catches_thresholds_set_after_the_usage_and_the_setting_validates(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->meteredSubscription($customer);
        $headers = $this->apiHeaders();
        $this->sendUsage($customer, 600); // 6000

        $this->postJson("/v1/subscriptions/{$subscription->id}", ['billing_thresholds' => ['amount_gte' => 0]], $headers)->assertStatus(400);
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['billing_thresholds' => ['reset_billing_cycle_anchor' => true]], $headers)->assertStatus(400);

        $this->postJson("/v1/subscriptions/{$subscription->id}", ['billing_thresholds' => ['amount_gte' => 5000]], $headers)
            ->assertOk()->assertJsonPath('billing_thresholds.amount_gte', 5000);
        $this->assertSame([], $this->thresholdInvoices($subscription));

        $this->travel(2)->seconds();
        app(BillingEngine::class)->run();
        [$invoice] = $this->thresholdInvoices($subscription);
        $this->assertSame(6000, $invoice->total);

        app(BillingEngine::class)->run();
        $this->assertCount(1, $this->thresholdInvoices($subscription));

        $this->postJson("/v1/subscriptions/{$subscription->id}", ['billing_thresholds' => ''], $headers)->assertOk()->assertJsonPath('billing_thresholds', null);
        $this->sendUsage($customer, 900);
        $this->assertCount(1, $this->thresholdInvoices($subscription));
    }

    public function test_legacy_usage_records_count_and_are_not_billed_twice(): void
    {
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['usage_type' => 'metered', 'unit_amount' => 10]);
        $subscription = $this->makeSubscription($customer, [['price' => $price->id]], ['billing_thresholds' => ['amount_gte' => 1000]]);
        $item = $subscription->items()->sole();
        $record = fn (int $quantity) => $this->postJson("/v1/subscription_items/{$item->id}/usage_records", ['quantity' => $quantity], $this->apiHeaders())->assertOk();

        $record(150);
        $this->travel(2)->seconds();
        app(BillingEngine::class)->run();
        [$invoice] = $this->thresholdInvoices($subscription);
        $this->assertSame(1500, $invoice->total);

        $record(20);
        $this->pay($invoice);
        $this->assertSame(200, $this->renew($subscription)->total);
    }
}
