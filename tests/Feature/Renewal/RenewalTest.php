<?php

namespace Tests\Feature\Renewal;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Payments\Providers\FakeProvider;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\DunningService;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\SubscriptionService;
use App\Billing\Support\Period;
use App\Models\BillingSettings;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class RenewalTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
        FakeProvider::$nextOutcome = PaymentStatus::Succeeded;
    }

    /** A charge_automatically subscription whose first period (already paid) ends one month after $this->start. */
    private function subscription(array $attributes = [], bool $paid = true): Subscription
    {
        $subscription = Subscription::create($attributes + [
            'customer_id' => $this->makeCustomer()->id,
            'status' => SubscriptionStatus::Active,
            'collection_method' => 'charge_automatically',
            'currency' => 'usd',
            'billing_cycle_anchor' => $this->start,
            'current_period_start' => $this->start,
            'current_period_end' => $this->start->addMonth(),
        ]);

        SubscriptionItem::create(['subscription_id' => $subscription->id, 'price_id' => $this->makePrice()->id, 'quantity' => 1]);

        $invoices = app(InvoiceService::class);
        $invoice = $invoices->finalize($invoices->draftForSubscription(
            $subscription,
            BillingReason::SubscriptionCreate,
            advance: new Period($subscription->current_period_start, $subscription->current_period_end),
            trial: $subscription->status === SubscriptionStatus::Trialing,
        ));
        $subscription->update(['latest_invoice_id' => $invoice->id]);

        if ($paid && $invoice->isOpen()) {
            $invoices->markPaid($invoice->refresh(), outOfBand: true);
        }

        return $subscription->refresh();
    }

    private function tick(string $to = 'now'): void
    {
        if ($to !== 'now') {
            $this->travelTo($this->start->modify($to));
        }

        app(BillingEngine::class)->run();
    }

    private function renewalInvoice(Subscription $subscription): Invoice
    {
        return Invoice::query()->where('subscription_id', $subscription->id)
            ->where('billing_reason', BillingReason::SubscriptionCycle)->latest('created_at')->latest('id')->firstOrFail();
    }

    /** @return list<array> payment_request payloads in emission order */
    private function requests(Invoice $invoice): array
    {
        return Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)
            ->orderBy('created_at')->orderBy('id')->get()->map(fn (Event $e) => $e->data['payment_request'])->all();
    }

    public function test_renewal_within_grace_keeps_the_subscription_active(): void
    {
        $subscription = $this->subscription();

        $this->tick('+1 month');
        $subscription->refresh();
        $invoice = $this->renewalInvoice($subscription);

        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($subscription->current_period_end->eq($this->start->addMonths(2)));
        $this->assertSame(InvoiceStatus::Open, $invoice->status);
        $this->assertSame(1000, $invoice->amount_due);
        $this->assertTrue($invoice->grace_ends_at->eq($this->start->addMonth()->addHours(24)));

        $this->tick('+1 month +23 hours');
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertSame(0, Event::query()->where('type', 'invoice.overdue')->count());
    }

    public function test_payment_requests_repeat_every_six_hours_with_incrementing_attempts(): void
    {
        $invoice = $this->renewalInvoice($this->renewedSubscription());

        foreach (['+6 hours', '+12 hours', '+18 hours'] as $offset) {
            $this->tick('+1 month '.$offset);
            $this->tick(); // a second run in the same minute must not duplicate anything
        }

        $requests = $this->requests($invoice);
        $this->assertSame([1, 2, 3, 4], array_column($requests, 'attempt'));
        $this->assertSame(['grace'], array_unique(array_column($requests, 'phase')));
        $this->assertSame($invoice->id.':2', $requests[1]['dedupe_key']);
        $this->assertSame($this->start->addMonth()->addHours(12)->getTimestamp(), $requests[1]['next_request_at']);
        $this->assertNull($requests[3]['next_request_at']);
        $this->assertSame(1000, $requests[0]['amount_due']);
        $this->assertArrayHasKey('hosted_invoice_url', Event::query()->where('type', 'invoice.payment_requested')->first()->data);
    }

    public function test_canceling_a_subscription_stops_payment_requests_for_its_open_invoices(): void
    {
        $subscription = $this->renewedSubscription();
        $invoice = $this->renewalInvoice($subscription);

        app(SubscriptionService::class)->cancel($subscription->refresh());
        $this->tick('+1 month +2 days');

        $this->assertCount(1, $this->requests($invoice));
        $this->assertSame(0, Event::query()->where('type', 'invoice.overdue')->count());
        $this->assertSame(InvoiceStatus::Open, $invoice->refresh()->status);
    }

    public function test_no_report_after_the_grace_window_makes_the_subscription_past_due_and_a_report_recovers_it(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month');
        $invoice = $this->renewalInvoice($subscription);

        $this->tick('+1 month +24 hours');

        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Open, $invoice->refresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'invoice.overdue')->count());
        $this->assertSame(
            'active',
            Event::query()->where('type', 'customer.subscription.updated')->latest('created_at')->latest('id')->first()->previous_attributes['status'],
        );

        $this->tick('+1 month +25 hours');
        $this->assertSame(1, Event::query()->where('type', 'invoice.overdue')->count());

        app(InvoiceService::class)->markPaid($invoice, outOfBand: true);

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->tick('+1 month +10 days');
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_a_renewal_processed_late_keeps_the_grace_window_anchored_at_the_renewal_time(): void
    {
        $subscription = $this->subscription();

        $this->tick('+1 month +3 days'); // scheduler was down since before the renewal

        $requests = $this->requests($this->renewalInvoice($subscription));
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'invoice.overdue')->count());
        $this->assertSame([[1, 'dunning']], array_map(fn ($r) => [$r['attempt'], $r['phase']], $requests));
        $this->assertSame($this->start->addMonth()->addDays(4)->getTimestamp(), $requests[0]['next_request_at']);
    }

    public function test_dunning_requests_follow_the_retry_days_then_the_subscription_is_canceled(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month');
        $invoice = $this->renewalInvoice($subscription);
        $graceEnd = '+1 month +24 hours';

        $this->tick($graceEnd);
        foreach ([1, 3, 5, 7] as $day) {
            $this->tick($graceEnd.' +'.$day.' days');
        }

        $dunning = array_values(array_filter($this->requests($invoice), fn ($r) => $r['phase'] === 'dunning'));
        $this->assertSame([5, 6, 7, 8], array_column($dunning, 'attempt'));
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);

        $this->tick($graceEnd.' +14 days');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->status);
        $this->assertSame('payment_failed', $subscription->cancellation_details['reason']);
        $this->assertSame(InvoiceStatus::Open, $invoice->refresh()->status);
        $this->assertNull($invoice->next_payment_request_at);
        $this->assertSame(1, Event::query()->where('type', 'customer.subscription.deleted')->count());

        $requested = count($this->requests($invoice));
        $this->tick($graceEnd.' +20 days');
        $this->assertCount($requested, $this->requests($invoice));
    }

    public function test_final_action_unpaid_with_uncollectible_invoice_is_configurable_through_the_api(): void
    {
        $this->getJson('/v1/billing_settings', $this->apiHeaders())->assertOk()
            ->assertJsonPath('renewal_grace_hours', 24)->assertJsonPath('dunning_retry_days', [1, 3, 5, 7]);

        $this->postJson('/v1/billing_settings', ['dunning_retry_days' => [3, 1]], $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/billing_settings', ['payment_request_interval_hours' => 30], $this->apiHeaders())->assertStatus(400);
        $this->postJson('/v1/billing_settings', ['final_action' => 'unpaid', 'mark_uncollectible' => true, 'dunning_max_days' => 10], $this->apiHeaders())
            ->assertOk()->assertJsonPath('final_action', 'unpaid')->assertJsonPath('mark_uncollectible', true);
        $this->assertSame(1, BillingSettings::query()->count());

        $subscription = $this->subscription();
        $this->tick('+1 month');
        $this->tick('+1 month +24 hours +10 days');

        $this->assertSame(SubscriptionStatus::Unpaid, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Uncollectible, $this->renewalInvoice($subscription)->status);
    }

    public function test_an_unpaid_first_invoice_expires_the_incomplete_subscription_and_voids_the_invoice(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Incomplete], paid: false);
        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();

        foreach (['now', '+6 hours', '+12 hours', '+18 hours', '+22 hours'] as $offset) {
            $this->tick($offset);
        }

        $this->assertSame(SubscriptionStatus::Incomplete, $subscription->refresh()->status);
        $this->assertSame(4, count($this->requests($invoice)));
        $this->assertSame('incomplete', $this->requests($invoice)[0]['phase']);

        $this->tick('+23 hours');
        $this->assertSame(SubscriptionStatus::IncompleteExpired, $subscription->refresh()->status);
        $this->assertSame(InvoiceStatus::Void, $invoice->refresh()->status);
        $this->assertSame(0, Event::query()->where('type', 'invoice.overdue')->count());
    }

    public function test_trial_end_activates_the_subscription_and_bills_the_first_period(): void
    {
        $subscription = $this->subscription([
            'status' => SubscriptionStatus::Trialing,
            'trial_start' => $this->start,
            'trial_end' => $this->start->addDays(14),
            'current_period_end' => $this->start->addDays(14),
            'billing_cycle_anchor' => $this->start->addDays(14),
        ]);

        $this->tick('+12 days');
        $this->assertSame(1, Event::query()->where('type', 'customer.subscription.trial_will_end')->count());
        $this->tick('+13 days');
        $this->assertSame(1, Event::query()->where('type', 'customer.subscription.trial_will_end')->count());
        $this->assertSame(SubscriptionStatus::Trialing, $subscription->refresh()->status);

        $this->tick('+14 days');

        $invoice = $this->renewalInvoice($subscription->refresh());
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame(1000, $invoice->amount_due);
        $this->assertTrue($subscription->current_period_end->eq($this->start->addDays(14)->addMonth()));
        $this->assertCount(1, $this->requests($invoice));
    }

    public function test_cancel_at_period_end_cancels_without_a_renewal_invoice(): void
    {
        $subscription = $this->subscription(['cancel_at_period_end' => true]);

        $this->tick('+1 month');

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
        $this->assertSame(1, $subscription->invoices()->count());
    }

    public function test_pause_collection_keeps_renewal_invoices_as_drafts_until_it_resumes(): void
    {
        $subscription = $this->subscription([
            'pause_collection_behavior' => 'keep_as_draft',
            'pause_collection_resumes_at' => $this->start->addMonths(2)->addDay(),
        ]);

        $this->tick('+1 month');
        $invoice = $this->renewalInvoice($subscription);
        $this->assertSame(InvoiceStatus::Draft, $invoice->status);
        $this->assertSame([], $this->requests($invoice));

        $this->tick('+2 months');
        $this->tick('+2 months +1 day');
        $subscription->refresh();
        $this->assertNull($subscription->pause_collection_behavior);
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue(Event::query()->where('type', 'customer.subscription.updated')->get()->contains(fn (Event $e) => isset($e->previous_attributes['pause_collection'])));
        $this->assertSame(InvoiceStatus::Draft, $invoice->refresh()->status);
    }

    public function test_pause_collection_void_closes_the_renewal_invoice_without_requests(): void
    {
        $subscription = $this->subscription(['pause_collection_behavior' => 'void']);

        $this->tick('+1 month');
        $invoice = $this->renewalInvoice($subscription);

        $this->assertSame(InvoiceStatus::Void, $invoice->status);
        $this->assertSame([], $this->requests($invoice));
    }

    public function test_a_provider_that_charges_off_session_pays_the_renewal_or_fails_into_dunning(): void
    {
        config(['billing.payments.default' => 'fake']);

        $paying = $this->subscription();
        $this->tick('+1 month');
        $this->assertSame(InvoiceStatus::Paid, $this->renewalInvoice($paying)->status);

        FakeProvider::$nextOutcome = PaymentStatus::Failed;
        $this->tick('+2 months');
        $invoice = $this->renewalInvoice($paying->refresh());

        $this->assertSame(InvoiceStatus::Open, $invoice->status);
        $this->assertSame(1, $invoice->attempt_count);
        $this->assertSame(SubscriptionStatus::PastDue, $paying->refresh()->status);
        $this->assertNotNull($invoice->dunning_started_at);
    }

    public function test_a_reported_failure_in_the_grace_window_starts_dunning_immediately_and_later_reports_do_not_move_it(): void
    {
        $subscription = $this->subscription();
        $this->tick('+1 month');
        $invoice = $this->renewalInvoice($subscription);

        $dunning = app(DunningService::class);
        $this->travelTo($this->start->addMonth()->addHours(2));
        $dunning->paymentFailed($invoice);
        $startedAt = $invoice->refresh()->dunning_started_at;

        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->assertTrue($invoice->next_payment_request_at->eq($startedAt->addDay()));

        $this->travelTo($this->start->addMonth()->addHours(5));
        $dunning->paymentFailed($invoice->refresh());

        $this->assertSame(2, $invoice->refresh()->attempt_count);
        $this->assertTrue($invoice->dunning_started_at->eq($startedAt));
        $this->assertSame(1, count($this->requests($invoice)));
    }

    private function renewedSubscription(): Subscription
    {
        $subscription = $this->subscription();
        $this->tick('+1 month');

        return $subscription;
    }
}
