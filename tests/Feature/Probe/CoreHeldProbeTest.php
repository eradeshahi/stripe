<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\Period;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CoreHeldProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
    }

    private function subscription(array $price = []): Subscription
    {
        $subscription = Subscription::create([
            'customer_id' => $this->makeCustomer()->id,
            'status' => SubscriptionStatus::Active,
            'collection_method' => 'charge_automatically',
            'currency' => 'usd',
            'billing_cycle_anchor' => $this->start,
            'current_period_start' => $this->start,
            'current_period_end' => $this->start->addMonth(),
        ]);
        SubscriptionItem::create(['subscription_id' => $subscription->id, 'price_id' => $this->makePrice($price)->id, 'quantity' => 1]);

        $invoices = app(InvoiceService::class);
        $invoice = $invoices->finalize($invoices->draftForSubscription($subscription, BillingReason::SubscriptionCreate,
            advance: new Period($subscription->current_period_start, $subscription->current_period_end)));
        $invoices->markPaid($invoice->refresh(), outOfBand: true);

        return $subscription->refresh();
    }

    private function tick(string $to): void
    {
        $this->travelTo($this->start->modify($to));
        app(BillingEngine::class)->run();
    }

    private function cycleInvoices(Subscription $subscription)
    {
        return Invoice::query()->where('subscription_id', $subscription->id)
            ->where('billing_reason', BillingReason::SubscriptionCycle)->orderBy('created_at')->orderBy('id')->get();
    }

    public function test_marking_the_only_overdue_invoice_uncollectible_returns_a_past_due_subscription_to_active(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month +2 days');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);

        $overdue = $this->cycleInvoices($subscription)->first();
        $this->postJson("/v1/invoices/{$overdue->id}/mark_uncollectible", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'uncollectible');

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_renewals_held_while_unpaid_are_released_when_pause_collection_is_lifted_after_recovery(): void
    {
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid'], $this->apiHeaders())->assertOk();
        $subscription = $this->subscription();
        $this->tick('+1 month +16 days');
        $this->tick('+2 months +1 hour');
        $this->assertSame(SubscriptionStatus::Unpaid, $subscription->refresh()->status);
        [$overdue, $held] = $this->cycleInvoices($subscription)->all();

        $headers = $this->apiHeaders();
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ['behavior' => 'keep_as_draft']], $headers)->assertOk();
        $this->postJson("/v1/invoices/{$overdue->id}/pay", ['payment_reference' => 'late'], $headers)->assertOk();
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ''], $headers)->assertOk()->assertJsonPath('pause_collection', null);
        $this->tick('+2 months +2 hours');

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Open, $held->refresh()->status);
    }

    public function test_a_past_due_subscription_marks_its_customer_delinquent(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month +2 days');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);

        $this->getJson("/v1/customers/{$subscription->customer_id}", $this->apiHeaders())->assertOk()->assertJsonPath('delinquent', true);
    }

    public function test_final_action_unpaid_stops_payment_requests_on_the_other_open_invoices(): void
    {
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid'], $this->apiHeaders())->assertOk();
        $subscription = $this->subscription(['recurring_interval' => 'week']);
        $subscription->update(['current_period_end' => $this->start->addWeek()]);

        $this->tick('+1 week');
        $this->tick('+2 weeks');
        $this->tick('+3 weeks');
        $this->tick('+1 week +15 days');
        $this->assertSame(SubscriptionStatus::Unpaid, $subscription->refresh()->status);
        $third = $this->cycleInvoices($subscription)->get(2);
        $this->assertSame(InvoiceStatus::Open, $third->refresh()->status);
        $requested = Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $third->id)->count();

        $this->tick('+4 weeks');

        $this->assertSame($requested, Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $third->id)->count());
    }

    public function test_recovering_from_unpaid_does_not_finalize_drafts_kept_by_an_earlier_pause_collection(): void
    {
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid'], $this->apiHeaders())->assertOk();
        $subscription = $this->subscription();
        $headers = $this->apiHeaders();
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ['behavior' => 'keep_as_draft']], $headers)->assertOk();
        $this->tick('+1 month +1 hour');
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ''], $headers)->assertOk();
        $this->tick('+2 months +1 hour');
        $this->tick('+2 months +16 days');
        $this->assertSame(SubscriptionStatus::Unpaid, $subscription->refresh()->status);
        [$kept, $overdue] = $this->cycleInvoices($subscription)->all();

        $this->postJson("/v1/invoices/{$overdue->id}/pay", ['payment_reference' => 'late'], $headers)->assertOk();

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Draft, $kept->refresh()->status);
    }

    public function test_a_paused_subscription_bills_no_paused_periods_and_is_not_dunned_while_paused(): void
    {
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid'], $this->apiHeaders())->assertOk();
        $subscription = $this->subscription();
        $this->tick('+1 month +1 hour');
        $this->postJson("/v1/subscriptions/{$subscription->id}/pause", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'paused');

        $this->tick('+1 month +16 days');
        $this->tick('+3 months +1 hour');

        $this->assertCount(1, $this->cycleInvoices($subscription));
        $this->assertNull($this->cycleInvoices($subscription)->first()->dunning_ended_at);
        $this->postJson("/v1/subscriptions/{$subscription->id}/resume", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'active');
    }
}
