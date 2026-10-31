<?php

namespace Tests\Feature\Schedules;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SchedulesTest extends TestCase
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
        $this->postJson('/v1/billing_settings', ['final_action' => 'keep_past_due'], $this->apiHeaders())->assertOk();
    }

    /** @param  list<array<string, mixed>>  $phases */
    private function create(array $phases, array $extra = []): TestResponse
    {
        return $this->postJson('/v1/subscription_schedules', $extra + [
            'customer' => $this->customer->id,
            'phases' => $phases,
            'default_settings' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 7]],
        ], $this->apiHeaders());
    }

    private function twoPhases(): array
    {
        return [
            ['items' => [['price' => $this->basic->id, 'quantity' => 1]], 'iterations' => 1],
            ['items' => [['price' => $this->pro->id, 'quantity' => 2]], 'iterations' => 2, 'metadata' => ['tier' => 'pro']],
        ];
    }

    private function tickTo(string $to): void
    {
        $this->travelTo($this->start->modify($to));
        app(BillingEngine::class)->run();
    }

    private function eventTypes(): array
    {
        return Event::query()->orderBy('id')->pluck('type')->all();
    }

    public function test_creating_a_schedule_starts_a_subscription_from_the_first_phase(): void
    {
        $response = $this->create($this->twoPhases(), ['metadata' => ['source' => 'sales']])->assertOk()
            ->assertJsonPath('object', 'subscription_schedule')
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('end_behavior', 'release')
            ->assertJsonPath('current_phase.start_date', $this->start->getTimestamp())
            ->assertJsonPath('current_phase.end_date', $this->start->addMonth()->getTimestamp())
            ->assertJsonPath('phases.1.end_date', $this->start->addMonths(3)->getTimestamp())
            ->assertJsonPath('metadata.source', 'sales');

        $schedule = SubscriptionSchedule::query()->findOrFail($response->json('id'));
        $subscription = Subscription::query()->findOrFail($schedule->subscription_id);

        $this->assertStringStartsWith('sub_sched_', $schedule->id);
        $this->assertSame($schedule->id, $subscription->schedule_id);
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame($this->basic->id, $subscription->items()->firstOrFail()->price_id);
        $this->assertContains('subscription_schedule.created', $this->eventTypes());
        $this->getJson("/v1/subscriptions/{$subscription->id}", $this->apiHeaders())->assertJsonPath('schedule', $schedule->id);
    }

    public function test_the_engine_moves_through_phases_and_releases_the_subscription_at_the_end(): void
    {
        $id = $this->create($this->twoPhases())->json('id');
        $subscription = SubscriptionSchedule::query()->findOrFail($id)->subscription;

        $this->tickTo('+1 month');

        $schedule = SubscriptionSchedule::query()->findOrFail($id);
        $item = $subscription->refresh()->items()->firstOrFail();

        $this->assertSame(1, $schedule->current_phase_position);
        $this->assertSame($this->pro->id, $item->price_id);
        $this->assertSame(2, $item->quantity);
        $this->assertSame('pro', $subscription->metadata['tier']);
        $this->assertSame(5000, Invoice::query()->findOrFail($subscription->latest_invoice_id)->total);
        $this->assertContains('subscription_schedule.updated', $this->eventTypes());

        $this->tickTo('+3 months');

        $schedule->refresh();
        $this->assertSame('completed', $schedule->status);
        $this->assertNotNull($schedule->completed_at);
        $this->assertNull($subscription->refresh()->schedule_id);
        $this->assertFalse($subscription->status->isTerminal());
        $this->assertContains('subscription_schedule.completed', $this->eventTypes());
    }

    public function test_end_behavior_cancel_ends_the_subscription_when_the_last_phase_is_over(): void
    {
        $id = $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 2]], ['end_behavior' => 'cancel'])->json('id');
        $subscription = SubscriptionSchedule::query()->findOrFail($id)->subscription;

        $this->assertSame($this->start->addMonths(2)->getTimestamp(), $subscription->cancel_at->getTimestamp());

        $this->tickTo('+2 months');

        $this->assertSame('completed', SubscriptionSchedule::query()->findOrFail($id)->status);
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
    }

    public function test_a_future_start_date_waits_for_the_engine_to_activate_the_schedule(): void
    {
        $startsAt = $this->start->addDays(10);
        $id = $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 1]], ['start_date' => $startsAt->getTimestamp()])
            ->assertJsonPath('status', 'not_started')
            ->assertJsonPath('subscription', null)
            ->json('id');

        $this->assertSame(0, Subscription::query()->count());

        $this->tickTo('+10 days');

        $schedule = SubscriptionSchedule::query()->findOrFail($id);
        $this->assertSame('active', $schedule->status);
        $this->assertSame($startsAt->getTimestamp(), $schedule->subscription->current_period_start->getTimestamp());
    }

    public function test_updating_the_current_phase_changes_the_live_subscription_and_future_phases_are_replaced(): void
    {
        $id = $this->create($this->twoPhases())->json('id');
        $schedule = SubscriptionSchedule::query()->findOrFail($id);
        $phase = $this->twoPhases()[0];
        $phase['items'][0]['quantity'] = 3;

        $this->travelTo($this->start->addDays(15));
        $this->postJson("/v1/subscription_schedules/{$id}", [
            'phases' => [$phase, ['items' => [['price' => $this->pro->id]], 'iterations' => 1]],
            'proration_behavior' => 'none',
        ], $this->apiHeaders())
            ->assertOk()
            ->assertJsonCount(2, 'phases')
            ->assertJsonPath('phases.1.end_date', $this->start->addMonths(2)->getTimestamp());

        $this->assertSame(3, $schedule->subscription->items()->firstOrFail()->quantity);

        $this->postJson("/v1/subscription_schedules/{$id}", [
            'phases' => [['start_date' => $this->start->addDay()->getTimestamp()] + $phase],
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'phases[0][start_date]');
    }

    public function test_release_hands_the_subscription_back_and_cancel_ends_both(): void
    {
        $subscription = $this->makeSubscription($this->customer, $this->basic);
        $headers = $this->apiHeaders();

        $id = $this->postJson('/v1/subscription_schedules', ['from_subscription' => $subscription->id], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('phases.0.end_date', $subscription->current_period_end->getTimestamp())
            ->json('id');

        $this->postJson('/v1/subscription_schedules', ['from_subscription' => $subscription->id], $headers)->assertStatus(400);

        $this->postJson("/v1/subscription_schedules/{$id}/release", [], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'released')
            ->assertJsonPath('subscription', null)
            ->assertJsonPath('released_subscription', $subscription->id);

        $this->assertNull($subscription->refresh()->schedule_id);
        $this->postJson("/v1/subscription_schedules/{$id}/release", [], $headers)->assertStatus(400);

        $other = $this->create($this->twoPhases())->json('id');
        $managed = SubscriptionSchedule::query()->findOrFail($other)->subscription;

        $this->postJson("/v1/subscription_schedules/{$other}/cancel", [], $headers)->assertOk()->assertJsonPath('status', 'canceled');

        $this->assertSame(SubscriptionStatus::Canceled, $managed->refresh()->status);
        $this->assertContains('subscription_schedule.canceled', $this->eventTypes());
    }

    public function test_a_subscription_canceled_elsewhere_cancels_its_schedule(): void
    {
        $id = $this->create($this->twoPhases())->json('id');
        $subscription = SubscriptionSchedule::query()->findOrFail($id)->subscription;

        $this->deleteJson("/v1/subscriptions/{$subscription->id}", [], $this->apiHeaders())->assertOk();
        app(BillingEngine::class)->run();

        $this->assertSame('canceled', SubscriptionSchedule::query()->findOrFail($id)->status);
    }

    public function test_schedules_are_invisible_across_accounts_and_cannot_reference_foreign_prices(): void
    {
        $id = $this->create($this->twoPhases())->json('id');
        $other = $this->createAccount('Other Co');
        $foreignPrice = $this->inMode(false, fn () => $this->makePrice(), $other);

        $this->getJson("/v1/subscription_schedules/{$id}", $this->apiHeaders(account: $other))->assertNotFound();
        $this->create([['items' => [['price' => $foreignPrice->id]], 'iterations' => 1]])->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
        $this->create([['items' => [['price' => $this->basic->id]], 'iterations' => 1, 'end_date' => $this->start->addMonth()->getTimestamp()]])
            ->assertStatus(400);
    }
}
