<?php

namespace Tests\Feature\Subscriptions;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\SubscriptionService;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\TestCase;

/** Pause = full freeze with a credit for the unused paid time; resume = a new period from the resume moment. */
class PauseTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2027-01-01 00:00:00'); // January: 31 days, 3100 = 100 a day
        $this->travelTo($this->start);
    }

    private function at(string $modifier): CarbonImmutable
    {
        return $this->start->modify($modifier);
    }

    private function tick(string $modifier): void
    {
        $this->travelTo($this->at($modifier));
        app(BillingEngine::class)->run();
    }

    private function paidSubscription(array $items = []): Subscription
    {
        $subscription = $this->makeSubscription(
            items: $items ?: [['price' => $this->makePrice(['unit_amount' => 3100])->id, 'quantity' => 1]],
            options: ['collection_method' => 'charge_automatically'],
        );
        app(InvoiceService::class)->markPaid($subscription->latestInvoice, outOfBand: true);

        return $subscription->refresh();
    }

    private function pause(Subscription $subscription, array $params = []): void
    {
        $this->postJson("/v1/subscriptions/{$subscription->id}/pause", $params, $this->apiHeaders())->assertOk()->assertJsonPath('status', 'paused');
    }

    private function requests(Invoice $invoice): int
    {
        return Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)->count();
    }

    public function test_a_paused_subscription_does_nothing_over_several_periods(): void
    {
        $subscription = $this->paidSubscription();
        $this->tick('+10 days');
        $this->pause($subscription);
        $events = Event::query()->count();

        foreach (['+24 days', '+1 month +1 hour', '+2 months +2 days', '+3 months +20 days'] as $moment) {
            $this->tick($moment);
        }

        $this->assertSame($events, Event::query()->count(), 'no invoice, upcoming, period roll or request while paused');
        $this->assertSame(1, Invoice::query()->where('subscription_id', $subscription->id)->count());
        $this->assertEquals($this->at('+1 month'), $subscription->refresh()->current_period_end);
        $this->assertSame(SubscriptionStatus::Paused, $subscription->status);
    }

    public function test_pausing_mid_period_credits_the_unused_time(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));

        $this->pause($subscription);

        $credit = InvoiceItem::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame(-2100, $credit->amount); // 21 unused days of 31
        $this->assertTrue($credit->proration);
        $this->assertNull($credit->invoice_id);
        $this->assertSame(['source' => 'pause'], $credit->metadata);
        $this->assertStringContainsString('while paused', $credit->description);
        $this->assertEquals($this->at('+10 days'), $subscription->refresh()->paused_at);
    }

    public function test_resume_starts_a_new_period_invoiced_at_price_minus_the_credit(): void
    {
        $subscription = $this->paidSubscription();
        $this->tick('+10 days');
        $this->pause($subscription);
        $this->tick('+2 months +4 days 12:00');

        $resumed = $this->postJson("/v1/subscriptions/{$subscription->id}/resume", [], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('paused_at', null)
            ->assertJsonPath('billing_cycle_anchor', $this->at('+2 months +4 days 12:00')->getTimestamp())
            ->assertJsonPath('current_period_start', $this->at('+2 months +4 days 12:00')->getTimestamp())
            ->assertJsonPath('current_period_end', $this->at('+3 months +4 days 12:00')->getTimestamp());

        $invoice = Invoice::query()->findOrFail($resumed->json('latest_invoice'));
        $this->assertSame(1000, $invoice->total);
        $this->assertSame(1000, $invoice->amount_due);
        $this->assertSame(1, $this->requests($invoice));
        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->count());
        $this->assertSame(1, Event::query()->where('type', 'customer.subscription.resumed')->count());

        app(InvoiceService::class)->markPaid($invoice, outOfBand: true);
        $this->tick('+3 months +4 days 12:00'); // the next renewal follows the new anchor
        $this->assertSame(1, Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_cycle')->count());
    }

    public function test_proration_behavior_none_skips_the_credit(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->pause($subscription, ['proration_behavior' => 'none']);
        $this->travelTo($this->at('+20 days'));

        $resumed = app(SubscriptionService::class)->resume($subscription);

        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->where('proration', true)->count());
        $this->assertSame(3100, $resumed->latestInvoice->total);
        $this->postJson("/v1/subscriptions/{$subscription->id}/pause", ['proration_behavior' => 'always_invoice'], $this->apiHeaders())->assertStatus(400);
    }

    public function test_an_open_invoice_frozen_by_the_pause_resumes_with_its_grace_shifted(): void
    {
        $subscription = $this->paidSubscription();
        $this->tick('+1 month');
        $this->tick('+1 month +6 hours'); // renewal requested at 0h and 6h; grace ends at +24h
        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_cycle')->sole();
        $this->pause($subscription);

        $this->tick('+1 month +10 days');
        $this->assertSame(2, $this->requests($renewal));
        $this->assertFalse(Event::query()->where('type', 'invoice.overdue')->exists());

        $this->postJson("/v1/subscriptions/{$subscription->id}/resume", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'active');
        $renewal->refresh();
        // Frozen for 9 days 18 hours: grace (Feb 2 00:00) and the next request (Feb 1 12:00) move by that much.
        $this->assertEquals($this->at('+1 month +10 days +18 hours'), $renewal->grace_ends_at);
        $this->assertEquals($this->at('+1 month +10 days +6 hours'), $renewal->next_payment_request_at);

        $this->tick('+1 month +10 days +6 hours');
        $this->assertSame(3, $this->requests($renewal));
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->tick('+1 month +10 days +18 hours +1 minute');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->assertTrue(Event::query()->where('type', 'invoice.overdue')->where('object_id', $renewal->id)->exists());
    }

    public function test_pause_collection_stops_requests_on_open_invoices_until_it_is_unset(): void
    {
        $subscription = $this->paidSubscription();
        $this->tick('+1 month +1 hour'); // renewal requested once; grace ends at +24h
        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_cycle')->sole();
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ['behavior' => 'keep_as_draft']], $this->apiHeaders())->assertOk();

        $this->tick('+1 month +5 days');
        $this->assertSame(1, $this->requests($renewal));
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->postJson("/v1/invoices/{$renewal->id}/request_payment", [], $this->apiHeaders())->assertStatus(409);

        $this->travelTo($this->at('+1 month +6 days'));
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['pause_collection' => ''], $this->apiHeaders())->assertOk();
        $this->assertEquals($this->at('+1 month +6 days +23 hours'), $renewal->refresh()->grace_ends_at);

        $this->tick('+1 month +6 days +6 hours'); // the 07:00 request, moved by the 5 days 23 hours collection was paused
        $this->assertSame(2, $this->requests($renewal));
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_metered_usage_is_billed_up_to_the_pause_and_rejected_while_paused(): void
    {
        $metered = $this->makePrice(['unit_amount' => 5, 'usage_type' => 'metered']);
        $subscription = $this->paidSubscription([['price' => $this->makePrice(['unit_amount' => 3100])->id, 'quantity' => 1], ['price' => $metered->id]]);
        $item = $subscription->items->firstWhere('price_id', $metered->id);
        $services = app(SubscriptionService::class);
        $this->travelTo($this->at('+5 days'));
        $services->recordUsage($item, 10, null, 'increment', null);
        $this->travelTo($this->at('+10 days'));
        $this->pause($subscription);

        $this->travelTo($this->at('+15 days'));
        $this->assertThrows(fn () => $services->recordUsage($item->refresh(), 99, null, 'increment', null), BillingException::class);

        $resumed = $services->resume($subscription);
        $usage = $resumed->latestInvoice->lines()->where('subscription_item_id', $item->id)->sole();
        $this->assertSame(50, $usage->amount);
        $this->assertEquals($this->at('+10 days'), $usage->period_end);
        $this->assertSame(3100 - 2100 + 50, $resumed->latestInvoice->total);
    }

    public function test_a_trial_paused_midway_keeps_its_remaining_trial(): void
    {
        $subscription = $this->makeSubscription(options: ['collection_method' => 'charge_automatically', 'trial_period_days' => 14]);
        $this->tick('+4 days');
        $this->pause($subscription);
        $this->tick('+20 days');

        $resumed = app(SubscriptionService::class)->resume($subscription);

        $this->assertSame(SubscriptionStatus::Trialing, $resumed->status);
        $this->assertEquals($this->at('+30 days'), $resumed->trial_end);
        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->count());
        $this->assertSame(1, Invoice::query()->where('subscription_id', $subscription->id)->count());
    }

    public function test_schedule_phases_wait_while_the_subscription_is_paused(): void
    {
        $basic = $this->makePrice(['unit_amount' => 3100]);
        $pro = $this->makePrice(['unit_amount' => 9000]);
        $schedule = $this->postJson('/v1/subscription_schedules', [
            'customer' => $this->makeCustomer()->id,
            'phases' => [['items' => [['price' => $basic->id]], 'iterations' => 1], ['items' => [['price' => $pro->id]], 'iterations' => 2]],
        ], $this->apiHeaders())->assertOk();
        $subscription = Subscription::query()->findOrFail($schedule->json('subscription'));
        app(SubscriptionService::class)->pause($subscription); // e.g. reached at trial end; the API refuses managed ones

        $this->tick('+1 month +2 days');

        $this->assertSame($basic->id, $subscription->items()->sole()->price_id);
        $this->assertSame(0, Event::query()->where('type', 'subscription_schedule.updated')->count());
    }

    public function test_a_scheduled_resume_happens_exactly_at_resumes_at_on_a_test_clock(): void
    {
        $headers = $this->apiHeaders();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->start->getTimestamp()], $headers)->assertOk()->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'c@example.com', 'test_clock' => $clock], $headers)->assertOk()->json('id');
        $id = $this->postJson('/v1/subscriptions', [
            'customer' => $customer, 'items' => [['price' => $this->makePrice(['unit_amount' => 3100])->id]], 'payment_behavior' => 'allow_incomplete',
        ], $headers)->assertOk()->json('id');
        $this->postJson('/v1/invoices/'.Subscription::query()->find($id)->latest_invoice_id.'/pay', ['payment_reference' => 'first'], $headers)->assertOk();

        $resumesAt = $this->at('+40 days 08:30')->getTimestamp();
        $this->postJson("/v1/subscriptions/{$id}/pause", ['resumes_at' => $resumesAt], $headers)->assertOk()->assertJsonPath('pause_resumes_at', $resumesAt);
        $this->postJson("/v1/subscriptions/{$id}/pause", [], $headers)->assertStatus(409);

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->at('+50 days')->getTimestamp()], $headers)->assertOk();

        $subscription = Subscription::query()->find($id);
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame($resumesAt, $subscription->current_period_start->getTimestamp());
        $this->assertSame(0, $subscription->latestInvoice->total); // paused at the period start: the whole 3100 was credited
        $this->assertSame(2, $subscription->invoices()->count()); // the first one and the resume invoice: no renewal while paused
    }

    public function test_the_dashboard_explains_the_credit_and_pauses_without_it_on_request(): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => 'admin@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin,
        ]));
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));

        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])
            ->mountAction('pause')->assertMountedActionModalSee('21.00 USD')
            ->fillForm(['credit' => false])->callMountedAction();

        $this->assertSame(SubscriptionStatus::Paused, $subscription->refresh()->status);
        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->count());

        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])
            ->mountAction('resume')->assertMountedActionModalSee('A new billing period starts now')
            ->callMountedAction();

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertEquals($this->at('+10 days'), $subscription->current_period_start);
    }
}
