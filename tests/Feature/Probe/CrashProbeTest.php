<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\Period;
use App\Models\BillingMeter;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\TestClock;
use Carbon\CarbonImmutable;
use RuntimeException;
use Tests\TestCase;

class CrashProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
    }

    private function subscription(SubscriptionStatus $status = SubscriptionStatus::Active): Subscription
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

        if ($status !== SubscriptionStatus::Incomplete) {
            $invoices->markPaid($invoice->refresh(), outOfBand: true);
        }

        return $subscription->refresh();
    }

    /** A draft whose automatic finalization is due (as left by a metered renewal). */
    private function deferredDraft(Subscription $subscription): Invoice
    {
        $draft = app(InvoiceService::class)->draftForSubscription($subscription, BillingReason::SubscriptionCycle,
            advance: new Period($subscription->current_period_start, $subscription->current_period_end));
        $draft->update(['automatically_finalizes_at' => now()->subMinute()]);

        return $draft;
    }

    public function test_test_clock_left_advancing_by_a_killed_request_can_be_advanced_again(): void
    {
        $headers = $this->apiHeaders();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->start->getTimestamp()], $headers)->json('id');

        // The advance request committed 'advancing' and then the process died (timeout, OOM, deploy).
        TestClock::query()->whereKey($clock)->update(['status' => 'advancing', 'advancing_to' => $this->start->addDay()]);
        $this->travel(2)->hours();

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->start->addDays(2)->getTimestamp()], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'ready');
    }

    public function test_one_failing_incomplete_expiry_does_not_stop_renewals_of_the_account(): void
    {
        $incomplete = $this->subscription(SubscriptionStatus::Incomplete);
        $active = $this->subscription();

        Subscription::updating(function (Subscription $s) use ($incomplete): void {
            if ($s->id === $incomplete->id && $s->status === SubscriptionStatus::IncompleteExpired) {
                throw new RuntimeException('crash while expiring');
            }
        });

        $this->travelTo($this->start->addMonth()->addMinute());
        app(BillingEngine::class)->run();

        $this->assertTrue($active->refresh()->current_period_start->equalTo($this->start->addMonth()));
    }

    public function test_one_failing_deferred_draft_does_not_block_the_other_drafts(): void
    {
        $poison = $this->deferredDraft($this->subscription());
        $healthy = $this->deferredDraft($this->subscription());

        Invoice::updating(function (Invoice $invoice) use ($poison): void {
            if ($invoice->id === $poison->id && $invoice->status === InvoiceStatus::Open) {
                throw new RuntimeException('crash while finalizing');
            }
        });

        app(BillingEngine::class)->run();

        $this->assertSame(InvoiceStatus::Draft, $poison->refresh()->status);
        $this->assertNotSame(InvoiceStatus::Draft, $healthy->refresh()->status);
    }

    public function test_crash_after_finalizing_a_pause_collection_void_draft_does_not_leave_it_open(): void
    {
        $subscription = $this->subscription();
        $draft = $this->deferredDraft($subscription);
        $subscription->update(['pause_collection_behavior' => 'void']);

        $crashed = false;
        Invoice::updating(function (Invoice $invoice) use (&$crashed): void {
            if (! $crashed && $invoice->status === InvoiceStatus::Void) {
                $crashed = true;
                throw new RuntimeException('crash while voiding');
            }
        });

        app(BillingEngine::class)->run();
        $this->travel(1)->minutes();
        app(BillingEngine::class)->run();

        $this->assertTrue($crashed);
        $this->assertSame(InvoiceStatus::Void, $draft->refresh()->status);
    }

    public function test_meter_creation_that_crashes_before_its_event_leaves_no_meter_behind(): void
    {
        Event::creating(function (Event $event): void {
            if ($event->type === 'billing.meter.created') {
                throw new RuntimeException('crash while recording the event');
            }
        });

        $this->postJson('/v1/billing/meters', ['display_name' => 'API', 'event_name' => 'api_calls', 'default_aggregation' => ['formula' => 'sum']], $this->apiHeaders())
            ->assertServerError();

        $this->assertSame(0, BillingMeter::query()->count());
    }

    public function test_test_clock_is_not_ready_without_its_ready_event(): void
    {
        $headers = $this->apiHeaders();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->start->getTimestamp()], $headers)->json('id');

        Event::creating(function (Event $event): void {
            if ($event->type === 'test_helpers.test_clock.ready') {
                throw new RuntimeException('crash while recording the event');
            }
        });

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->start->addDay()->getTimestamp()], $headers)
            ->assertServerError();

        $this->assertNotSame('ready', TestClock::query()->find($clock)->status);
    }
}
