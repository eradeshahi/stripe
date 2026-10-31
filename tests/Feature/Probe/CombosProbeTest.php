<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\SubscriptionService;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CombosProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2027-01-01 00:00:00');
        $this->travelTo($this->start);
    }

    private function tick(string $to): void
    {
        $this->travelTo($this->start->modify($to));
        app(BillingEngine::class)->run();
    }

    /** Active charge_automatically subscription whose first invoice is paid. */
    private function paidSubscription(array $items = []): Subscription
    {
        $subscription = $this->makeSubscription(items: $items ?: null, options: ['collection_method' => 'charge_automatically']);
        app(InvoiceService::class)->markPaid($subscription->latestInvoice, outOfBand: true);

        return $subscription->refresh();
    }

    public function test_a_renewal_in_grace_when_paused_keeps_its_remaining_grace_after_resume(): void
    {
        $subscription = $this->paidSubscription();
        $this->tick('+1 month +1 hour'); // renewal invoice open, grace running
        app(SubscriptionService::class)->pause($subscription);
        $this->tick('+1 month +3 days'); // grace would have ended, but collection is frozen

        $resumed = app(SubscriptionService::class)->resume($subscription, ['billing_cycle_anchor' => 'unchanged', 'proration_behavior' => 'none']);

        $this->assertSame(SubscriptionStatus::Active, $resumed->status);
        $this->assertFalse(Event::query()->where('type', 'invoice.overdue')->exists());
        $renewal = Invoice::query()->where('billing_reason', BillingReason::SubscriptionCycle)->firstOrFail();
        $this->assertEquals($this->start->modify('+1 month +3 days +23 hours'), $renewal->grace_ends_at);
    }

    public function test_proration_invoice_created_while_collection_is_paused_with_void_is_not_collected(): void
    {
        $subscription = $this->paidSubscription();
        $services = app(SubscriptionService::class);
        $services->update($subscription, ['pause_collection' => ['behavior' => 'void']]);

        $updated = $services->update($subscription, [
            'items' => [['id' => $subscription->items->first()->id, 'price' => $this->makePrice(['unit_amount' => 2000])->id]],
            'proration_behavior' => 'always_invoice',
        ]);

        $this->assertSame(InvoiceStatus::Void, $updated->latestInvoice->status);
        $this->assertFalse(Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $updated->latest_invoice_id)->exists());
    }

    public function test_canceling_with_invoice_now_during_the_renewal_finalization_window_keeps_last_periods_usage(): void
    {
        $metered = $this->makePrice(['unit_amount' => 5, 'usage_type' => 'metered']);
        $subscription = $this->paidSubscription([['price' => $this->makePrice()->id, 'quantity' => 1], ['price' => $metered->id]]);
        $item = $subscription->items->firstWhere('price_id', $metered->id);
        app(SubscriptionService::class)->recordUsage($item, 100, null, 'increment', null);

        $this->tick('+1 month +10 minutes'); // renewal drafted, waits an hour for late usage
        $renewal = Invoice::query()->where('billing_reason', BillingReason::SubscriptionCycle)->firstOrFail();

        app(SubscriptionService::class)->cancel($subscription, invoiceNow: true);

        $this->assertNotNull(Invoice::query()->find($renewal->id), 'the renewal invoice billing last period\'s 500 of usage was deleted');
    }

    public function test_a_paused_subscription_is_canceled_when_its_cancel_at_is_reached(): void
    {
        $subscription = $this->paidSubscription();
        $services = app(SubscriptionService::class);
        $services->update($subscription, ['cancel_at_period_end' => true]);
        $services->pause($subscription);

        $this->tick('+1 month +1 day');

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
    }

    public function test_a_failed_attempt_on_a_send_invoice_invoice_not_yet_due_does_not_block_recovery(): void
    {
        $subscription = $this->makeSubscription(options: ['days_until_due' => 3]);
        $overdue = $subscription->latestInvoice;
        $this->tick('+4 days');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);

        $updated = app(SubscriptionService::class)->update($subscription, [
            'items' => [['id' => $subscription->items->first()->id, 'price' => $this->makePrice(['unit_amount' => 2000])->id]],
            'proration_behavior' => 'always_invoice',
        ]);
        $invoices = app(InvoiceService::class);
        $invoices->paymentFailed($updated->latestInvoice, 'card_declined'); // hosted payment failed; due in 3 days
        $invoices->recordPayment($overdue->refresh(), ['reference' => 'paid-overdue']);

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }
}
