<?php

namespace Tests\Feature\Probe;

use App\Billing\Services\BillingEngine;
use App\Billing\Services\SubscriptionService;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SchedulesProbeTest extends TestCase
{
    private CarbonImmutable $start;

    private Price $basic;

    private Price $pro;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
        $this->basic = $this->makePrice(['unit_amount' => 1000]);
        $this->pro = $this->makePrice(['unit_amount' => 2500]);
        $this->customer = $this->makeCustomer();
    }

    private function create(array $phases, array $extra = []): TestResponse
    {
        return $this->postJson('/v1/subscription_schedules', $extra + [
            'customer' => $this->customer->id,
            'phases' => $phases,
            'default_settings' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 7]],
        ], $this->apiHeaders())->assertOk();
    }

    private function tickTo(string $to): void
    {
        $this->travelTo($this->start->modify($to));
        app(BillingEngine::class)->run();
    }

    /** @return array{0: string, 1: string} clock id, customer id */
    private function clocked(): array
    {
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->start->getTimestamp()], $this->apiHeaders())->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'c@example.com', 'test_clock' => $clock], $this->apiHeaders())->json('id');

        return [$clock, $customer];
    }

    private function advance(string $clock, string $to): void
    {
        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->start->modify($to)->getTimestamp()], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'ready');
    }

    public function test_entering_a_phase_with_a_trial_starts_the_trial(): void
    {
        $trialEnd = $this->start->addMonth()->addDays(7);
        $schedule = $this->create([
            ['items' => [['price' => $this->basic->id]], 'iterations' => 1],
            ['items' => [['price' => $this->pro->id]], 'iterations' => 1, 'trial_end' => $trialEnd->getTimestamp()],
        ]);
        $first = Subscription::query()->findOrFail($schedule->json('subscription'))->latest_invoice_id;
        $this->postJson("/v1/invoices/{$first}/pay", ['payment_reference' => 'first'], $this->apiHeaders())->assertOk();

        $this->tickTo('+1 month');

        $subscription = Subscription::query()->findOrFail($schedule->json('subscription'));
        $this->assertSame('trialing', $subscription->status->value);
        $this->assertSame($trialEnd->getTimestamp(), $subscription->trial_end?->getTimestamp());
    }

    public function test_canceling_a_scheduled_subscription_cancels_its_schedule(): void
    {
        $schedule = $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 2]]);

        $this->deleteJson('/v1/subscriptions/'.$schedule->json('subscription'), [], $this->apiHeaders())->assertOk();

        $this->getJson('/v1/subscription_schedules/'.$schedule->json('id'), $this->apiHeaders())->assertJsonPath('status', 'canceled');
    }

    public function test_deleting_a_customer_cancels_its_not_started_schedule(): void
    {
        $schedule = $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 1]], ['start_date' => $this->start->addDays(5)->getTimestamp()]);

        $this->deleteJson('/v1/customers/'.$this->customer->id, [], $this->apiHeaders())->assertOk();

        $this->assertSame(SubscriptionSchedule::CANCELED, SubscriptionSchedule::query()->findOrFail($schedule->json('id'))->status);
    }

    public function test_updating_a_schedule_runs_at_the_test_clock_time(): void
    {
        [$clock, $customer] = $this->clocked();
        $schedule = $this->postJson('/v1/subscription_schedules', [
            'customer' => $customer,
            'phases' => [['items' => [['price' => $this->basic->id]], 'iterations' => 1]],
        ], $this->apiHeaders())->assertOk();
        $this->advance($clock, '+10 days');

        $this->postJson('/v1/subscription_schedules/'.$schedule->json('id'), [
            'phases' => [['start_date' => $this->start->getTimestamp(), 'items' => [['price' => $this->basic->id, 'quantity' => 3]], 'iterations' => 1]],
        ], $this->apiHeaders())->assertOk();

        $proration = InvoiceItem::query()->where('subscription_id', $schedule->json('subscription'))->where('amount', '>', 0)->firstOrFail();
        $this->assertSame($this->start->addDays(10)->getTimestamp(), $proration->period_start->getTimestamp());
    }

    public function test_test_clock_advance_starts_a_not_started_schedule_on_its_start_date(): void
    {
        [$clock, $customer] = $this->clocked();
        $schedule = $this->postJson('/v1/subscription_schedules', [
            'customer' => $customer,
            'start_date' => $this->start->addDays(10)->getTimestamp(),
            'phases' => [['items' => [['price' => $this->basic->id]], 'iterations' => 1]],
        ], $this->apiHeaders())->assertOk();

        $this->advance($clock, '+20 days');

        $subscription = Subscription::query()->findOrFail(SubscriptionSchedule::query()->findOrFail($schedule->json('id'))->subscription_id);
        $this->assertSame($this->start->addDays(10)->getTimestamp(), $subscription->created_at->getTimestamp());
    }

    public function test_a_phase_without_discounts_drops_the_previous_phase_coupon(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'forever'], $this->apiHeaders())->json('id');
        $schedule = $this->create([
            ['items' => [['price' => $this->basic->id]], 'iterations' => 1, 'discounts' => [['coupon' => $coupon]]],
            ['items' => [['price' => $this->pro->id]], 'iterations' => 1],
        ]);

        $this->tickTo('+1 month');

        $renewal = Invoice::query()->where('subscription_id', $schedule->json('subscription'))->latest('created_at')->latest('id')->firstOrFail();
        $this->assertSame(2500, $renewal->total);
    }

    public function test_iteration_phases_end_on_the_subscription_period_ends_at_month_end(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31 12:00:00'));

        $schedule = $this->create([
            ['items' => [['price' => $this->basic->id]], 'iterations' => 1],
            ['items' => [['price' => $this->pro->id]], 'iterations' => 1],
            ['items' => [['price' => $this->basic->id]], 'iterations' => 1],
        ]);

        $this->assertSame(CarbonImmutable::parse('2027-03-31 12:00:00')->getTimestamp(), $schedule->json('phases.1.end_date'));
    }

    public function test_updating_a_not_started_schedule_keeps_the_customer_currency(): void
    {
        $this->customer->update(['currency' => 'usd']);
        $euro = $this->makePrice(['currency' => 'eur']);
        $schedule = $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 1]], ['start_date' => $this->start->addDays(5)->getTimestamp()]);

        $this->postJson('/v1/subscription_schedules/'.$schedule->json('id'), [
            'phases' => [['items' => [['price' => $euro->id]], 'iterations' => 1]],
        ], $this->apiHeaders())->assertStatus(400);
    }

    public function test_upcoming_invoice_follows_the_next_phase(): void
    {
        $schedule = $this->create([
            ['items' => [['price' => $this->basic->id]], 'iterations' => 1],
            ['items' => [['price' => $this->pro->id]], 'iterations' => 1],
        ]);
        $this->travelTo($this->start->addDays(25));

        $this->getJson('/v1/invoices/upcoming?subscription='.$schedule->json('subscription'), $this->apiHeaders())
            ->assertOk()->assertJsonPath('total', 2500);
    }

    public function test_an_always_invoice_schedule_change_respects_paused_collection(): void
    {
        $subscription = $this->makeSubscription($this->customer, $this->basic);
        app(SubscriptionService::class)->update($subscription, ['pause_collection' => ['behavior' => 'void']]);
        $schedule = $this->postJson('/v1/subscription_schedules', ['from_subscription' => $subscription->id], $this->apiHeaders())->assertOk();

        $this->postJson('/v1/subscription_schedules/'.$schedule->json('id'), [
            'proration_behavior' => 'always_invoice',
            'phases' => [[
                'start_date' => $schedule->json('phases.0.start_date'),
                'end_date' => $schedule->json('phases.0.end_date'),
                'items' => [['price' => $this->basic->id, 'quantity' => 2]],
            ]],
        ], $this->apiHeaders())->assertOk();

        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_update')->firstOrFail();
        $this->assertSame('void', $invoice->status->value);
    }

    public function test_subscription_created_event_of_a_schedule_names_the_schedule(): void
    {
        $schedule = $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 1]]);

        $event = Event::query()->where('type', 'customer.subscription.created')->where('object_id', $schedule->json('subscription'))->firstOrFail();
        $this->assertSame($schedule->json('id'), $event->data['schedule']);
    }
}
