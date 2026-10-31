<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\BillingReason;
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

class RenewalProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
    }

    private function subscription(SubscriptionStatus $status = SubscriptionStatus::Active, bool $paid = true): Subscription
    {
        $subscription = Subscription::create([
            'customer_id' => $this->makeCustomer()->id,
            'status' => $status,
            'collection_method' => 'charge_automatically',
            'currency' => 'usd',
            'billing_cycle_anchor' => $this->start,
            'current_period_start' => $this->start,
            'current_period_end' => $this->start->addMonth(),
        ]);
        SubscriptionItem::create(['subscription_id' => $subscription->id, 'price_id' => $this->makePrice()->id, 'quantity' => 1]);

        $invoices = app(InvoiceService::class);
        $invoice = $invoices->finalize($invoices->draftForSubscription($subscription, BillingReason::SubscriptionCreate,
            advance: new Period($subscription->current_period_start, $subscription->current_period_end)));
        $subscription->update(['latest_invoice_id' => $invoice->id]);

        if ($paid) {
            $invoices->markPaid($invoice->refresh(), outOfBand: true);
        }

        return $subscription->refresh();
    }

    private function tick(string $to): void
    {
        $this->travelTo($this->start->modify($to));
        app(BillingEngine::class)->run();
    }

    private function requests(string $invoiceId): array
    {
        return Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoiceId)
            ->orderBy('created_at')->orderBy('id')->get()->map(fn (Event $e) => $e->data['payment_request'])->all();
    }

    /** @return array{0: string, 1: string} clock id, subscription id (first invoice paid) */
    private function clocked(): array
    {
        $headers = $this->apiHeaders();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->start->getTimestamp()], $headers)->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'c@example.com', 'test_clock' => $clock], $headers)->json('id');
        $sub = $this->postJson('/v1/subscriptions', ['customer' => $customer, 'items' => [['price' => $this->makePrice()->id]]], $headers)->assertOk();
        $this->postJson('/v1/invoices/'.$sub->json('latest_invoice').'/pay', ['payment_reference' => 'first'], $headers)->assertOk();

        return [$clock, $sub->json('id')];
    }

    private function advance(string $clock, string $to): void
    {
        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->start->modify($to)->getTimestamp()], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'ready');
    }

    public function test_catch_up_past_the_dunning_deadline_does_not_send_a_stale_grace_request_before_canceling(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month');
        $invoice = Invoice::query()->where('billing_reason', BillingReason::SubscriptionCycle)->firstOrFail();

        $this->tick('+1 month +20 days'); // scheduler was down through grace and the whole dunning window

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
        $this->assertCount(1, $this->requests($invoice->id));
    }

    public function test_catch_up_applies_a_missed_final_action_before_renewing_the_next_period(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month');
        $this->tick('+1 month +2 days');

        $this->tick('+2 months +1 hour'); // final action was due at +1 month +15 days, the next renewal at +2 months

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
        $this->assertSame(1, Invoice::query()->where('billing_reason', BillingReason::SubscriptionCycle)->count());
    }

    public function test_an_expired_incomplete_subscription_stops_collecting_its_partially_paid_first_invoice(): void
    {
        $subscription = $this->subscription(SubscriptionStatus::Incomplete, paid: false);
        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();
        app(InvoiceService::class)->recordPayment($invoice, ['amount' => 300, 'reference' => 'partial']);

        $this->tick('now');
        $this->tick('+23 hours');
        $this->assertSame(SubscriptionStatus::IncompleteExpired, $subscription->refresh()->status);
        $requested = count($this->requests($invoice->id));

        $this->tick('+3 days');

        $this->assertSame(0, Event::query()->where('type', 'invoice.overdue')->count());
        $this->assertCount($requested, $this->requests($invoice->id));
    }

    public function test_advancing_a_test_clock_over_the_upcoming_window_emits_invoice_upcoming(): void
    {
        [$clock] = $this->clocked();

        $this->advance($clock, '+1 month');

        $this->assertSame(1, Event::query()->where('type', 'invoice.upcoming')->count());
    }

    public function test_a_test_clock_requests_payment_for_invoices_released_from_unpaid_at_their_own_time(): void
    {
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid'], $this->apiHeaders())->assertOk();
        [$clock, $subId] = $this->clocked();

        $this->advance($clock, '+1 month +16 days');
        $this->advance($clock, '+2 months +1 day');
        $this->assertSame('unpaid', Subscription::find($subId)->status->value);

        $overdue = Invoice::query()->where('subscription_id', $subId)->where('status', 'open')->value('id');
        $this->postJson("/v1/invoices/{$overdue}/pay", ['payment_reference' => 'late'], $this->apiHeaders())->assertOk();
        $released = Invoice::query()->where('subscription_id', $subId)->where('status', 'open')->value('id');
        $this->assertNotNull($released);

        $this->advance($clock, '+2 months +20 days');

        $this->assertSame($this->start->modify('+2 months +1 day')->getTimestamp(), $this->requests($released)[0]['requested_at'] ?? null);
    }
}
