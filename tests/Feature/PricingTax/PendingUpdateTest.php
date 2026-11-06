<?php

namespace Tests\Feature\PricingTax;

use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PendingUpdateTest extends TestCase
{
    private Price $basic;

    private Price $pro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->basic = $this->makePrice(['unit_amount' => 3000]);
        $this->pro = $this->makePrice(['unit_amount' => 5000]);
    }

    /** A subscription charged by the merchant, created on 1 November (a 30 day period) with its first invoice paid. */
    private function subscription(array $options = [], int $quantity = 1): Subscription
    {
        $this->travelTo('2026-11-01 00:00:00');

        $subscription = $this->makeSubscription($this->makeCustomer(), [['price' => $this->basic->id, 'quantity' => $quantity]], $options + ['collection_method' => 'charge_automatically']);
        $first = Invoice::query()->findOrFail($subscription->latest_invoice_id);
        $first->isOpen() && app(InvoiceService::class)->recordPayment($first, ['reference' => 'first']);

        return $subscription->refresh();
    }

    private function pending(Subscription $subscription, array $params): TestResponse
    {
        return $this->postJson("/v1/subscriptions/{$subscription->id}", $params + ['payment_behavior' => 'pending_if_incomplete'], $this->apiHeaders());
    }

    private function itemId(Subscription $subscription): string
    {
        return $subscription->items()->value('id');
    }

    /** @return list<string> */
    private function events(): array
    {
        return Event::query()->orderBy('id')->pluck('type')->all();
    }

    private function timestamp(string $time): int
    {
        return CarbonImmutable::parse($time)->getTimestamp();
    }

    public function test_an_upgrade_waits_for_its_prorations_invoice_and_is_applied_when_it_is_paid(): void
    {
        $subscription = $this->subscription();
        $itemId = $this->itemId($subscription);
        $this->travelTo('2026-11-16 00:00:00');

        $response = $this->pending($subscription, ['items' => [['id' => $itemId, 'price' => $this->pro->id]]])->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('items.data.0.price.id', $this->basic->id)
            ->assertJsonPath('pending_update.subscription_items.0.id', $itemId)
            ->assertJsonPath('pending_update.subscription_items.0.price', $this->pro->id)
            ->assertJsonPath('pending_update.trial_end', null)
            ->assertJsonPath('pending_update.expires_at', $this->timestamp('2026-11-16 23:00:00'));

        // Half the period is left: 3 000 credited, 5 000 charged, both halved.
        $invoice = Invoice::query()->findOrFail($response->json('latest_invoice'));
        $this->assertSame(['open', 'subscription_update', 1000, 1000], [$invoice->status->value, $invoice->billing_reason->value, $invoice->total, $invoice->amount_due]);
        $this->assertSame([-1500, 2500], $invoice->lines()->orderBy('amount')->pluck('amount')->all());
        $this->assertTrue(Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)->exists());

        $this->postJson("/v1/invoices/{$invoice->id}/pay", ['payment_reference' => 'ref_1'], $this->apiHeaders())->assertOk();

        $this->getJson("/v1/subscriptions/{$subscription->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('items.data.0.price.id', $this->pro->id)
            ->assertJsonPath('pending_update', null)
            ->assertJsonPath('latest_invoice', $invoice->id);
        $this->assertContains('customer.subscription.pending_update_applied', $this->events());
        $this->assertNotContains('customer.subscription.pending_update_expired', $this->events());
        // The prorations were billed once, with the pending update.
        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->count());
    }

    public function test_an_unpaid_update_expires_after_23_hours_and_its_invoice_is_voided(): void
    {
        $subscription = $this->subscription();
        $this->travelTo('2026-11-16 00:00:00');
        $invoiceId = $this->pending($subscription, ['items' => [['id' => $this->itemId($subscription), 'quantity' => 2]]])->assertOk()->json('latest_invoice');

        $this->travelTo('2026-11-16 22:59:00');
        app(BillingEngine::class)->run();
        $this->assertNotNull($subscription->refresh()->pending_update);

        $this->travelTo('2026-11-16 23:00:01');
        app(BillingEngine::class)->run();

        $subscription->refresh();
        $this->assertNull($subscription->pending_update);
        $this->assertSame(1, $subscription->items()->value('quantity'));
        $this->assertSame('void', Invoice::query()->findOrFail($invoiceId)->status->value);
        $this->assertSame(1, collect($this->events())->filter(fn ($type) => $type === 'customer.subscription.pending_update_expired')->count());

        $this->postJson("/v1/invoices/{$invoiceId}/pay", ['payment_reference' => 'late'], $this->apiHeaders())->assertStatus(400);
        $this->assertSame(1, $subscription->items()->value('quantity'));
    }

    public function test_an_unpaid_pending_invoice_never_makes_the_subscription_past_due(): void
    {
        // A grace window shorter than the 23 hours of the update, and a failed payment report.
        $this->postJson('/v1/billing_settings', ['renewal_grace_hours' => 2, 'payment_request_interval_hours' => 1], $this->apiHeaders())->assertOk();
        $subscription = $this->subscription();
        $this->travelTo('2026-11-16 00:00:00');
        $invoiceId = $this->pending($subscription, ['items' => [['id' => $this->itemId($subscription), 'quantity' => 2]]])->assertOk()->json('latest_invoice');

        $this->postJson("/v1/invoices/{$invoiceId}/payment_failed", [], $this->apiHeaders())->assertOk();
        $this->travelTo('2026-11-16 05:00:00');
        app(BillingEngine::class)->run();

        $this->assertSame('active', $subscription->refresh()->status->value);
        $this->assertNotContains('invoice.overdue', $this->events());
        $this->assertSame(2, Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoiceId)->count());

        $this->postJson("/v1/invoices/{$invoiceId}/pay", ['payment_reference' => 'retry'], $this->apiHeaders())->assertOk();
        $this->assertSame([2, 'active'], [$subscription->items()->value('quantity'), $subscription->refresh()->status->value]);
    }

    public function test_a_pending_update_expires_at_the_period_end_at_the_latest(): void
    {
        $subscription = $this->subscription();
        $this->travelTo('2026-11-30 12:00:00');
        $invoiceId = $this->pending($subscription, ['items' => [['id' => $this->itemId($subscription), 'quantity' => 2]]])->assertOk()
            ->assertJsonPath('pending_update.expires_at', $this->timestamp('2026-12-01 00:00:00'))->json('latest_invoice');

        $this->travelTo('2026-12-01 00:00:00');
        app(BillingEngine::class)->run();

        $subscription->refresh();
        $this->assertNull($subscription->pending_update);
        $this->assertSame('void', Invoice::query()->findOrFail($invoiceId)->status->value);
        // The renewal bills the items as they are.
        $renewal = Invoice::query()->findOrFail($subscription->latest_invoice_id);
        $this->assertSame(['subscription_cycle', 3000], [$renewal->billing_reason->value, $renewal->total]);
    }

    public function test_voiding_the_invoice_or_requesting_another_update_drops_the_pending_one(): void
    {
        $subscription = $this->subscription();
        $itemId = $this->itemId($subscription);
        $this->travelTo('2026-11-16 00:00:00');

        $first = $this->pending($subscription, ['items' => [['id' => $itemId, 'quantity' => 2]]])->assertOk()->json('latest_invoice');
        $second = $this->pending($subscription, ['items' => [['id' => $itemId, 'quantity' => 3]]])->assertOk()
            ->assertJsonPath('pending_update.subscription_items.0.quantity', 3)->json('latest_invoice');

        $this->assertNotSame($first, $second);
        $this->assertSame('void', Invoice::query()->findOrFail($first)->status->value);
        // 3 x 3 000 for half a period less the 1 500 credit.
        $this->assertSame([3000, 'open'], [Invoice::query()->findOrFail($second)->total, Invoice::query()->findOrFail($second)->status->value]);
        $this->assertContains('customer.subscription.pending_update_expired', $this->events());

        $this->postJson("/v1/invoices/{$second}/void", [], $this->apiHeaders())->assertOk();

        $this->getJson("/v1/subscriptions/{$subscription->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('pending_update', null)->assertJsonPath('items.data.0.quantity', 1);
        $this->assertSame(2, collect($this->events())->filter(fn ($type) => $type === 'customer.subscription.pending_update_expired')->count());
        $this->assertNotContains('customer.subscription.pending_update_applied', $this->events());
    }

    public function test_an_update_with_nothing_to_pay_is_applied_at_once(): void
    {
        // A downgrade is a net credit: it goes to the customer's balance and the update applies when the invoice settles.
        $subscription = $this->subscription(quantity: 2);
        $this->travelTo('2026-11-16 00:00:00');

        $this->pending($subscription, ['items' => [['id' => $this->itemId($subscription), 'quantity' => 1]]])->assertOk()
            ->assertJsonPath('items.data.0.quantity', 1)->assertJsonPath('pending_update', null);
        // 6 000 -> 3 000 for half a period: 3 000 credited, 1 500 charged.
        $this->assertSame(-1500, Customer::query()->findOrFail($subscription->customer_id)->balance);
        $this->assertContains('customer.subscription.pending_update_applied', $this->events());

        // No prorations, no invoice, nothing to wait for.
        $before = Invoice::query()->count();
        $this->pending($subscription, ['items' => [['id' => $this->itemId($subscription), 'quantity' => 4]], 'proration_behavior' => 'none'])->assertOk()
            ->assertJsonPath('items.data.0.quantity', 4)->assertJsonPath('pending_update', null);
        $this->assertSame($before, Invoice::query()->count());

        // Changes inside a trial cost nothing either.
        $trial = $this->subscription(['trial_period_days' => 14]);
        $this->pending($trial, ['items' => [['id' => $this->itemId($trial), 'price' => $this->pro->id]]])->assertOk()
            ->assertJsonPath('status', 'trialing')->assertJsonPath('items.data.0.price.id', $this->pro->id)->assertJsonPath('pending_update', null);
    }

    public function test_ending_a_trial_waits_for_the_first_period_to_be_paid(): void
    {
        $subscription = $this->subscription(['trial_period_days' => 14]);
        $itemId = $this->itemId($subscription);
        $this->travelTo('2026-11-05 00:00:00');

        $response = $this->pending($subscription, ['trial_end' => 'now', 'items' => [['id' => $itemId, 'price' => $this->pro->id]]])->assertOk()
            ->assertJsonPath('status', 'trialing')
            ->assertJsonPath('items.data.0.price.id', $this->basic->id)
            ->assertJsonPath('pending_update.trial_end', $this->timestamp('2026-11-05 00:00:00'))
            ->assertJsonPath('pending_update.subscription_items.0.price', $this->pro->id);

        $invoice = Invoice::query()->findOrFail($response->json('latest_invoice'));
        $this->assertSame(['open', 5000], [$invoice->status->value, $invoice->amount_due]);

        $this->postJson("/v1/invoices/{$invoice->id}/pay", ['payment_reference' => 'ref_1'], $this->apiHeaders())->assertOk();

        $this->getJson("/v1/subscriptions/{$subscription->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('pending_update', null)
            ->assertJsonPath('items.data.0.price.id', $this->pro->id)
            ->assertJsonPath('trial_end', $this->timestamp('2026-11-05 00:00:00'))
            ->assertJsonPath('current_period_end', $this->timestamp('2026-12-05 00:00:00'));
        // The trial invoice and the one that was paid; applying the update billed nothing more.
        $this->assertSame(2, Invoice::query()->where('subscription_id', $subscription->id)->count());
    }

    public function test_a_trial_ended_early_starts_its_period_when_it_was_requested_not_when_it_was_paid(): void
    {
        $subscription = $this->subscription(['trial_period_days' => 14]);
        $this->travelTo('2026-11-05 00:00:00');
        $invoiceId = $this->pending($subscription, ['trial_end' => 'now'])->assertOk()->json('latest_invoice');

        $this->travelTo('2026-11-05 03:00:00');
        $this->postJson("/v1/invoices/{$invoiceId}/pay", ['payment_reference' => 'ref_1'], $this->apiHeaders())->assertOk();

        // The invoice covers 5 Nov to 5 Dec; paying three hours later does not shift the period.
        $this->getJson("/v1/subscriptions/{$subscription->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('trial_end', $this->timestamp('2026-11-05 00:00:00'))
            ->assertJsonPath('billing_cycle_anchor', $this->timestamp('2026-11-05 00:00:00'))
            ->assertJsonPath('current_period_start', $this->timestamp('2026-11-05 00:00:00'))
            ->assertJsonPath('current_period_end', $this->timestamp('2026-12-05 00:00:00'));
    }

    public function test_paying_after_expires_at_does_not_apply_the_update_even_before_the_engine_expires_it(): void
    {
        $subscription = $this->subscription();
        $this->travelTo('2026-11-16 00:00:00');
        $invoiceId = $this->pending($subscription, ['items' => [['id' => $this->itemId($subscription), 'quantity' => 2]]])->assertOk()->json('latest_invoice');

        // expires_at is 16 Nov 23:00; the engine has not run since.
        $this->travelTo('2026-11-17 00:30:00');
        $this->postJson("/v1/invoices/{$invoiceId}/pay", ['payment_reference' => 'late'], $this->apiHeaders())->assertOk();

        $subscription->refresh();
        $this->assertNull($subscription->pending_update);
        $this->assertNull($subscription->pending_update_expires_at);
        $this->assertSame(1, $subscription->items()->value('quantity'));
        $this->assertSame('paid', Invoice::query()->findOrFail($invoiceId)->status->value);
        $this->assertSame(1, collect($this->events())->filter(fn ($type) => $type === 'customer.subscription.pending_update_expired')->count());
        $this->assertNotContains('customer.subscription.pending_update_applied', $this->events());

        // Nothing is left for the engine to expire.
        app(BillingEngine::class)->run();
        $this->assertSame(1, collect($this->events())->filter(fn ($type) => $type === 'customer.subscription.pending_update_expired')->count());
    }

    public function test_only_the_documented_parameters_and_cases_are_supported(): void
    {
        $subscription = $this->subscription();
        $itemId = $this->itemId($subscription);
        $this->travelTo('2026-11-16 00:00:00');

        $this->pending($subscription, ['items' => [['id' => $itemId, 'quantity' => 2]], 'metadata' => ['k' => 'v']])
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported')->assertJsonPath('error.param', 'metadata');

        $yearly = $this->makePrice(['unit_amount' => 30000, 'recurring_interval' => 'year']);
        $this->pending($subscription, ['items' => [['id' => $itemId, 'price' => $yearly->id]]])
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported')->assertJsonPath('error.param', 'items');

        $invoiced = $this->makeSubscription($this->makeCustomer(), [['price' => $this->basic->id]], ['collection_method' => 'send_invoice', 'days_until_due' => 7]);
        $this->pending($invoiced, ['items' => [['id' => $this->itemId($invoiced), 'quantity' => 2]]])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported');

        $this->assertNull($subscription->refresh()->pending_update);
        $this->assertSame(1, $subscription->items()->value('quantity'));
        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->count());
    }
}
