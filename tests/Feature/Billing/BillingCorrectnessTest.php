<?php

namespace Tests\Feature\Billing;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\MeterEventIngestor;
use App\Billing\Services\SubscriptionLifecycle;
use App\Billing\Services\SubscriptionService;
use App\Billing\Support\Period;
use App\Models\BillingMeter;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class BillingCorrectnessTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 00:00:00');
        $this->travelTo($this->start);
    }

    private function coupon(string $id, int $percent): void
    {
        $this->postJson('/v1/coupons', ['id' => $id, 'percent_off' => $percent, 'duration' => 'forever'], $this->apiHeaders())->assertOk();
    }

    /** @param  list<array<string, mixed>>  $items */
    private function subscribe(array $items, array $options = [], ?Customer $customer = null): Subscription
    {
        return app(SubscriptionService::class)->create(
            $customer ?? $this->makeCustomer(['email' => uniqid().'@example.com']),
            $items,
            $options + ['collection_method' => 'send_invoice', 'payment_behavior' => 'allow_incomplete'],
        );
    }

    private function update(Subscription $subscription, array $params): Subscription
    {
        return app(SubscriptionService::class)->update($subscription, $params);
    }

    private function tick(string $to): void
    {
        $this->travelTo($this->start->modify($to));
        app(BillingEngine::class)->run();
    }

    /** @return list<int> */
    private function pendingAmounts(Subscription $subscription): array
    {
        return InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->orderBy('amount')->pluck('amount')->all();
    }

    private function latestCycleInvoice(Subscription $subscription): Invoice
    {
        return Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', BillingReason::SubscriptionCycle)->latest('created_at')->latest('id')->firstOrFail();
    }

    public function test_trial_ending_before_a_later_anchor_bills_a_prorated_stub(): void
    {
        $price = $this->makePrice(['unit_amount' => 10000]);
        $subscription = $this->subscribe([['price' => $price->id]], ['trial_period_days' => 7, 'billing_cycle_anchor' => $this->start->addMonth()->getTimestamp()]);

        $this->tick('+7 days');
        $this->assertSame((int) round(10000 * 23 / 30), $this->latestCycleInvoice($subscription)->total);
        app(InvoiceService::class)->markPaid($this->latestCycleInvoice($subscription), outOfBand: true);

        $this->tick('+1 month');
        $this->assertSame(10000, $this->latestCycleInvoice($subscription)->total);
    }

    public function test_proration_discounts_follow_the_item_and_stack_like_the_invoice(): void
    {
        $this->coupon('HALF', 50);
        $this->coupon('TEN', 10);
        $this->coupon('TWENTY', 20);
        $a = $this->makePrice(['unit_amount' => 10000]);
        $b = $this->makePrice(['unit_amount' => 10000]);

        $itemLevel = $this->subscribe([['price' => $a->id, 'discounts' => [['coupon' => 'HALF']]], ['price' => $b->id]]);
        $stacked = $this->subscribe([['price' => $b->id, 'quantity' => 2]], ['discounts' => [['coupon' => 'TEN'], ['coupon' => 'TWENTY']]]);

        $this->travelTo($this->start->addDays(15));

        $bItem = $itemLevel->items()->where('price_id', $b->id)->firstOrFail();
        $this->update($itemLevel, ['items' => [['id' => $bItem->id, 'quantity' => 2]]]);
        $this->assertSame([-5000, 10000], $this->pendingAmounts($itemLevel));

        $this->update($stacked, ['items' => [['id' => $stacked->items()->value('id'), 'quantity' => 1]]]);
        $this->assertSame([-7200, 3600], $this->pendingAmounts($stacked));
    }

    public function test_prorations_carry_the_item_tax_rates(): void
    {
        $rate = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false], $this->apiHeaders())->assertOk()->json('id');
        $subscription = $this->subscribe([['price' => $this->makePrice(['unit_amount' => 10000])->id, 'tax_rates' => [$rate]]]);

        $this->travelTo($this->start->addDays(15));
        $this->update($subscription, ['items' => [['id' => $subscription->items()->value('id'), 'quantity' => 2]]]);

        $rates = InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->pluck('tax_rate_ids')->all();
        $this->assertSame([[$rate], [$rate]], $rates);
    }

    public function test_cancel_at_in_a_later_period_credits_the_unused_part_of_the_renewal(): void
    {
        $subscription = $this->subscribe([['price' => $this->makePrice(['unit_amount' => 30000])->id]], ['cancel_at' => $this->start->addMonth()->addDays(9)->getTimestamp()]);

        $this->tick('+1 month');

        $this->assertSame(30000 - (int) round(30000 * 22 / 31), $this->latestCycleInvoice($subscription)->total);

        $this->tick('+1 month +10 days');
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
    }

    public function test_cancel_at_credit_is_rebuilt_on_item_changes_and_reversed_when_already_invoiced(): void
    {
        $subscription = $this->subscribe([['price' => $this->makePrice(['unit_amount' => 10000])->id]]);
        $item = $subscription->items()->first();

        $this->travelTo($this->start->addDays(15));
        $this->update($subscription, ['cancel_at' => $this->start->addDays(20)->getTimestamp()]);
        $this->assertSame([-3333], $this->pendingAmounts($subscription));

        $this->update($subscription, ['items' => [['id' => $item->id, 'quantity' => 2]], 'proration_behavior' => 'always_invoice']);

        $invoice = Invoice::query()->findOrFail($subscription->refresh()->latest_invoice_id);
        $this->assertEqualsCanonicalizing([-5000, 10000, -6667], $invoice->lines()->pluck('amount')->all());

        $this->update($subscription, ['cancel_at_period_end' => false, 'cancel_at' => null]);
        $this->assertSame([6667], $this->pendingAmounts($subscription));
    }

    public function test_cancel_at_period_end_follows_a_period_reset(): void
    {
        $subscription = $this->subscribe([['price' => $this->makePrice()->id]], ['cancel_at_period_end' => true]);

        $this->travelTo($this->start->addDays(15));
        $subscription = $this->update($subscription, ['billing_cycle_anchor' => 'now']);

        $this->assertTrue($subscription->cancel_at->equalTo($subscription->current_period_end));
        $this->assertTrue($subscription->current_period_end->greaterThan($this->start->addMonth()));
    }

    public function test_pending_items_are_claimed_by_exactly_one_invoice(): void
    {
        $customer = $this->makeCustomer();
        $invoices = app(InvoiceService::class);
        $item = InvoiceItem::create(['customer_id' => $customer->id, 'amount' => 5000, 'unit_amount' => 5000, 'quantity' => 1, 'currency' => 'usd', 'description' => 'Setup']);

        $lines = $invoices->pendingLines($customer->id, null, 'usd');
        $first = $invoices->createDraft($customer, []);
        $second = $invoices->createDraft($customer, []);

        $invoices->addLines($first, $lines);
        $invoices->addLines($second, $lines);

        $this->assertSame(1, $first->lines()->count());
        $this->assertSame(0, $second->lines()->count());
        $this->assertSame($first->id, $item->refresh()->invoice_id);
    }

    public function test_partially_paid_invoices_cannot_be_voided_and_keep_incomplete_expiry_from_voiding_them(): void
    {
        $subscription = $this->subscribe([['price' => $this->makePrice(['unit_amount' => 1000])->id]], ['collection_method' => 'charge_automatically', 'payment_behavior' => 'default_incomplete']);
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->recordPayment($subscription->latestInvoice, ['amount' => 400, 'reference' => 'ref_1']);

        $this->assertSame(600, $invoice->amount_remaining);

        try {
            $invoices->void($invoice);
            $this->fail('A partially paid invoice must not be voidable.');
        } catch (BillingException $e) {
            $this->assertSame('invoice_not_voidable', $e->errorCode);
        }

        $this->tick('+1 day');
        $this->assertSame(SubscriptionStatus::IncompleteExpired, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Open, $invoice->refresh()->status);
    }

    public function test_debit_balance_is_collected_in_full_and_credit_balance_is_capped(): void
    {
        $invoices = app(InvoiceService::class);

        $this->assertSame(['amount_due' => 6000, 'ending' => 0], $invoices->balanceEffect(1000, 5000));
        $this->assertSame(['amount_due' => 5000, 'ending' => 0], $invoices->balanceEffect(0, 5000));
        $this->assertSame(['amount_due' => 0, 'ending' => -1500], $invoices->balanceEffect(1000, -2500));
    }

    public function test_usage_reported_after_the_period_end_still_lands_on_the_renewal_invoice(): void
    {
        $meter = BillingMeter::create(['display_name' => 'Calls', 'event_name' => 'calls', 'aggregation' => 'sum']);
        $price = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id, 'unit_amount' => 10]);
        $customer = $this->makeCustomer();
        $subscription = $this->subscribe([['price' => $price->id]], [], $customer);
        $ingest = fn (int $value, $at) => app(MeterEventIngestor::class)->ingest([
            'event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer->id, 'value' => (string) $value], 'timestamp' => $at->getTimestamp(),
        ]);

        $this->travelTo($this->start->addDays(3));
        $ingest(3, now());

        $this->tick('+1 month');
        $draft = $this->latestCycleInvoice($subscription);
        $this->assertSame(InvoiceStatus::Draft, $draft->status);
        $this->assertSame(30, $draft->total);

        $ingest(2, $this->start->addMonth()->subSeconds(2));

        $this->tick('+1 month +2 hours');
        $invoice = $draft->refresh();
        $this->assertSame(InvoiceStatus::Open, $invoice->status);
        $this->assertSame(50, $invoice->total);
    }

    public function test_replacing_a_metered_item_on_the_same_meter_does_not_bill_the_usage_twice(): void
    {
        $meter = BillingMeter::create(['display_name' => 'Calls', 'event_name' => 'calls', 'aggregation' => 'sum']);
        $old = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id, 'unit_amount' => 10]);
        $new = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id, 'unit_amount' => 20]);
        $customer = $this->makeCustomer();
        $subscription = $this->subscribe([['price' => $old->id]], [], $customer);
        $ingest = fn (int $value) => app(MeterEventIngestor::class)->ingest(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer->id, 'value' => (string) $value]]);

        $this->travelTo($this->start->addDays(5));
        $ingest(10);
        $this->travelTo(now()->addMinute());
        $subscription = $this->update($subscription, ['items' => [['id' => $subscription->items()->value('id'), 'deleted' => true], ['price' => $new->id]]]);

        $this->assertSame([100], $this->pendingAmounts($subscription));

        $this->travelTo($this->start->addDays(6));
        $ingest(2);

        $item = $subscription->items()->firstOrFail();
        $this->assertSame(2, $item->usageBetween($subscription->current_period_start, CarbonImmutable::now()->addMinute()));
    }

    public function test_trial_end_follows_the_missing_payment_method_setting_only_when_none_is_on_file(): void
    {
        $price = $this->makePrice(['unit_amount' => 1000]);
        $settings = fn (string $behavior) => ['trial_settings' => ['end_behavior' => ['missing_payment_method' => $behavior]], 'trial_period_days' => 3];

        $customer = $this->makeCustomer(['email' => uniqid().'@example.com']);
        $withMethod = $this->subscribe([['price' => $price->id]], $settings('cancel') + ['default_payment_method' => $this->makePaymentMethod($customer)->id], $customer);
        $paused = $this->subscribe([['price' => $price->id]], $settings('pause'));
        $cancelled = $this->subscribe([['price' => $price->id]], $settings('cancel'));

        $this->tick('+3 days');

        $this->assertSame(SubscriptionStatus::Active, $withMethod->refresh()->status);
        $this->assertSame(1000, $this->latestCycleInvoice($withMethod)->total);
        $this->assertSame(SubscriptionStatus::Paused, $paused->refresh()->status);
        $this->assertSame(0, Invoice::query()->where('subscription_id', $paused->id)->where('billing_reason', BillingReason::SubscriptionCycle)->count());
        $this->assertSame(SubscriptionStatus::Canceled, $cancelled->refresh()->status);
    }

    public function test_recovering_from_unpaid_collects_the_renewals_held_as_drafts(): void
    {
        $subscription = $this->subscribe([['price' => $this->makePrice()->id]]);
        $held = app(InvoiceService::class)->draftForSubscription($subscription, BillingReason::SubscriptionCycle, advance: new Period($this->start->addMonth(), $this->start->addMonths(2)));
        app(InvoiceService::class)->hold($held);
        $subscription->update(['status' => SubscriptionStatus::Unpaid]);

        app(SubscriptionLifecycle::class)->recover($subscription->refresh());

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Open, $held->refresh()->status);
    }

    public function test_an_invoice_held_in_grace_while_unpaid_does_not_block_recovery(): void
    {
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid'], $this->apiHeaders())->assertOk();
        $subscription = $this->subscribe([['price' => $this->makePrice()->id]], ['collection_method' => 'charge_automatically']);
        $invoices = app(InvoiceService::class);
        $open = fn (int $months) => $invoices->finalize($invoices->draftForSubscription($subscription, BillingReason::SubscriptionCycle,
            advance: new Period($this->start->addMonths($months), $this->start->addMonths($months + 1))));
        $overdue = $open(1);
        $overdue->update(['grace_ends_at' => now()->subDays(15), 'dunning_started_at' => now()->subDays(15), 'dunning_ended_at' => now()]);
        $inGrace = $open(2);
        $inGrace->update(['grace_ends_at' => now()->addHours(12)]);
        app(SubscriptionLifecycle::class)->applyFinalAction($subscription->refresh());
        $this->assertSame(SubscriptionStatus::Unpaid, $subscription->refresh()->status);

        $this->travel(2)->days();
        $invoices->recordPayment($overdue->refresh(), ['out_of_band' => true]);

        $this->assertNotSame(SubscriptionStatus::Unpaid, $subscription->refresh()->status);
        $this->assertNotNull($inGrace->refresh()->next_payment_request_at);
        $this->assertNull($inGrace->held_at);
    }

    public function test_bulk_invoice_item_changes_emit_events(): void
    {
        $subscription = $this->subscribe([['price' => $this->makePrice(['unit_amount' => 10000])->id]]);
        $this->travelTo($this->start->addDays(15));

        $this->update($subscription, ['cancel_at' => $this->start->addDays(20)->getTimestamp()]);
        $credit = InvoiceItem::query()->where('subscription_id', $subscription->id)->sole();
        $this->update($subscription, ['cancel_at' => null]);
        $this->assertTrue(Event::query()->where('type', 'invoiceitem.deleted')->where('object_id', $credit->id)->exists());

        app(SubscriptionService::class)->cancel($subscription->refresh(), prorate: true);
        $moved = InvoiceItem::query()->whereNull('invoice_id')->sole();
        $this->assertSame(['subscription' => $subscription->id], Event::query()->where('type', 'invoiceitem.updated')->where('object_id', $moved->id)->sole()->previous_attributes);

        app(InvoiceService::class)->createDraft($subscription->customer, ['pending_invoice_items_behavior' => 'include']);
        $this->assertContains(['invoice' => null], Event::query()->where('type', 'invoiceitem.updated')->where('object_id', $moved->id)->pluck('previous_attributes')->all());
    }
}
