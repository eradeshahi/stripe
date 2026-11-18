<?php

namespace Tests\Feature\Subscriptions;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\MetricsService;
use App\Billing\Services\SubscriptionService;
use App\Mail\CustomerNotificationMail;
use App\Models\Discount;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Pause edge cases: amounts are worked out by hand for a 3100 price over 31-day January (100 a day). */
class PauseEdgeCasesTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2027-01-01 00:00:00');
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

    private function paidSubscription(array $options = []): Subscription
    {
        $subscription = $this->makeSubscription(
            items: [['price' => $this->makePrice(['unit_amount' => 3100])->id, 'quantity' => 1]],
            options: $options + ['collection_method' => 'charge_automatically'],
        );
        app(InvoiceService::class)->markPaid($subscription->latestInvoice, outOfBand: true);

        return $subscription->refresh();
    }

    private function services(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    private function pendingCredit(Subscription $subscription): int
    {
        return (int) InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')->sum('amount');
    }

    public function test_cancel_at_period_end_follows_the_new_period_after_resume(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+5 days'));
        $this->services()->update($subscription, ['cancel_at_period_end' => true]);
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+20 days'));

        $resumed = $this->services()->resume($subscription);

        $this->assertSame(1000, $resumed->latestInvoice->total); // 3100 - 2100 credit
        $this->assertEquals($this->at('+20 days +1 month'), $resumed->cancel_at);
        app(InvoiceService::class)->markPaid($resumed->latestInvoice, outOfBand: true);
        $this->tick('+1 month +1 hour');
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status, 'not ended at the old period end');
        $this->tick('+20 days +1 month');
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
    }

    public function test_a_cancel_at_credit_and_the_pause_credit_never_overlap(): void
    {
        $subscription = $this->paidSubscription();
        $this->services()->update($subscription, ['cancel_at' => $this->at('+20 days')->getTimestamp()]);
        $this->assertSame(-1100, $this->pendingCredit($subscription)); // Jan 21 - Feb 1

        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);

        $this->assertSame(-2100, $this->pendingCredit($subscription), 'only Jan 11 - Feb 1 is unused');
    }

    public function test_the_pause_preview_nets_out_a_cancel_at_credit_that_was_already_invoiced(): void
    {
        $pending = $this->paidSubscription();
        $invoiced = $this->paidSubscription();
        $this->services()->update($pending, ['cancel_at' => $this->at('+20 days')->getTimestamp()]);
        $this->services()->update($invoiced, ['cancel_at' => $this->at('+20 days')->getTimestamp(), 'proration_behavior' => 'always_invoice']);
        $this->assertSame([-1100, 0], [$this->pendingCredit($pending), $this->pendingCredit($invoiced)]);
        $this->travelTo($this->at('+10 days'));

        // The pending 1100 is dropped; the invoiced one is reversed (+1100) next to the 2100 pause credit.
        $this->assertSame([2100, 1000], [$this->services()->pauseCredit($pending), $this->services()->pauseCredit($invoiced)]);

        $this->services()->pause($pending);
        $this->services()->pause($invoiced);
        $this->assertSame([-2100, -1000], [$this->pendingCredit($pending), $this->pendingCredit($invoiced)]);
    }

    public function test_resuming_before_cancel_at_bills_only_up_to_cancel_at(): void
    {
        $subscription = $this->paidSubscription();
        $this->services()->update($subscription, ['cancel_at' => $this->at('+20 days')->getTimestamp()]);
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+14 days'));

        $resumed = $this->services()->resume($subscription);
        // New period Jan 15 - Feb 15 (3100), minus the pause credit (2100), minus Jan 21 - Feb 15 (25 days, 2500).
        $this->assertSame(-1500, $resumed->latestInvoice->total);
        $this->tick('+20 days');

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
        // Paid 3100 for Jan 1 - 11 and Jan 15 - 21 (16 days, 1600): 1500 is left as credit.
        $this->assertSame(-1500, $subscription->customer->refresh()->balance);
    }

    public function test_repeating_coupon_months_are_not_consumed_while_paused(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'repeating', 'duration_in_months' => 3], $this->apiHeaders())->json('id');
        $subscription = $this->paidSubscription(['coupon' => $coupon]);
        $this->assertSame(1550, $subscription->latestInvoice->total);
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->assertSame(-1050, $this->pendingCredit($subscription)); // 21 days of the discounted 1550
        $this->tick('+2 months +14 days'); // Mar 15: paused for 63 days

        $resumed = $this->services()->resume($subscription);
        $this->assertSame(500, $resumed->latestInvoice->total); // 1550 - 1050
        $this->assertEquals($this->at('+3 months +63 days'), Discount::query()->where('subscription_id', $subscription->id)->sole()->end);

        app(InvoiceService::class)->markPaid($resumed->latestInvoice, outOfBand: true);
        $this->tick('+3 months +14 days'); // Apr 15: still inside the shifted window
        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_cycle')->sole();
        $this->assertSame(1550, $renewal->total);
    }

    public function test_resuming_exactly_at_the_old_period_boundary_with_an_unchanged_anchor(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+1 month'));

        $resumed = $this->services()->resume($subscription, ['billing_cycle_anchor' => 'unchanged']);

        $this->assertEquals($this->at('+2 months'), $resumed->current_period_end);
        $this->assertSame(1000, $resumed->latestInvoice->total); // the full February (3100) minus 2100
        app(InvoiceService::class)->markPaid($resumed->latestInvoice, outOfBand: true);
        $this->tick('+1 month +1 hour');
        $this->assertSame(0, Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', 'subscription_cycle')->count());
    }

    public function test_double_pause_and_resume_bills_exactly_the_time_used(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+14 days'));
        $first = $this->services()->resume($subscription)->latestInvoice; // Jan 15 - Feb 15: 3100 - 2100
        app(InvoiceService::class)->markPaid($first, outOfBand: true);
        $this->travelTo($this->at('+19 days'));
        $this->services()->pause($subscription);
        $this->assertSame(-2600, $this->pendingCredit($subscription)); // Jan 20 - Feb 15: 26 of 31 days
        $this->tick('+1 month');

        $second = $this->services()->resume($subscription)->latestInvoice;

        $this->assertSame(1000, $first->total);
        $this->assertSame(500, $second->total);
        // 3100 + 1000 + 500 = 4600: Jan 1 - 11 (1000) + Jan 15 - 20 (500) + a full period from Feb 1 (3100).
        $this->assertSame(2, Event::query()->where('type', 'customer.subscription.paused')->count());
        $this->assertSame(2, Event::query()->where('type', 'customer.subscription.resumed')->count());
    }

    public function test_a_scheduled_resume_runs_once_even_when_resumed_by_hand_first(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription, ['resumes_at' => $this->at('+20 days')->getTimestamp()]);
        $this->travelTo($this->at('+15 days'));
        app(InvoiceService::class)->markPaid($this->services()->resume($subscription)->latestInvoice, outOfBand: true);
        $this->tick('+20 days');
        $this->tick('+20 days +1 second');

        $this->assertSame(1, Event::query()->where('type', 'customer.subscription.resumed')->count());
        $this->assertSame(2, Invoice::query()->where('subscription_id', $subscription->id)->count());
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_pausing_is_refused_outside_active_and_trialing(): void
    {
        $incomplete = $this->makeSubscription(options: ['collection_method' => 'charge_automatically', 'payment_behavior' => 'default_incomplete']);
        $this->assertSame(SubscriptionStatus::Incomplete, $incomplete->status);
        $this->postJson("/v1/subscriptions/{$incomplete->id}/pause", [], $this->apiHeaders())->assertStatus(409);

        $pastDue = $this->paidSubscription();
        $this->tick('+1 month +2 days');
        $this->assertSame(SubscriptionStatus::PastDue, $pastDue->refresh()->status);
        $this->postJson("/v1/subscriptions/{$pastDue->id}/pause", [], $this->apiHeaders())->assertStatus(409);
    }

    public function test_paused_subscriptions_are_left_out_of_mrr_and_upcoming_renewals(): void
    {
        $subscription = $this->paidSubscription();
        $metrics = app(MetricsService::class);
        $this->travelTo($this->at('+27 days'));
        $this->assertSame(1, $metrics->upcomingRenewals()->count());
        $this->assertSame(3100, $metrics->overview('usd')['mrr']);

        $this->services()->pause($subscription);

        $this->assertSame(0, $metrics->upcomingRenewals()->count());
        $this->assertSame(0, $metrics->overview('usd')['mrr']);
        $this->assertSame(0, $metrics->overview('usd')['active_subscribers']);
    }

    public function test_pending_invoice_items_wait_for_the_resume_invoice(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->tick('+3 months'); // a long pause: nothing happens
        $this->postJson('/v1/invoiceitems', ['customer' => $subscription->customer_id, 'subscription' => $subscription->id, 'amount' => 700, 'currency' => 'usd'], $this->apiHeaders())->assertOk();
        $this->tick('+5 months');
        $this->assertSame(1, Invoice::query()->where('subscription_id', $subscription->id)->count());

        $resumed = $this->services()->resume($subscription);

        $this->assertSame(3100 - 2100 + 700, $resumed->latestInvoice->total);
    }

    public function test_customers_get_no_payment_emails_while_paused_and_the_resume_invoice_after(): void
    {
        Mail::fake();
        config(['billing.sandbox.email_customers' => true]); // checks email content, not the test-mode recipient rule
        $subscription = $this->paidSubscription();
        $this->tick('+1 month +1 hour'); // renewal finalized and requested
        $before = Mail::sent(CustomerNotificationMail::class)->count();
        $this->assertGreaterThan(0, $before);
        $this->services()->pause($subscription);

        foreach (['+1 month +7 hours', '+1 month +2 days', '+1 month +20 days', '+2 months +5 days'] as $moment) {
            $this->tick($moment);
        }

        $this->assertSame($before, Mail::sent(CustomerNotificationMail::class)->count());
        $this->services()->resume($subscription);
        $this->assertGreaterThan($before, Mail::sent(CustomerNotificationMail::class)->count());
    }

    public function test_a_paused_trial_sends_no_trial_notice_until_its_remaining_trial_runs_out(): void
    {
        $subscription = $this->makeSubscription(
            items: [['price' => $this->makePrice(['unit_amount' => 3100])->id, 'quantity' => 1]],
            options: ['collection_method' => 'charge_automatically', 'trial_period_days' => 14],
        );
        $this->tick('+4 days');
        $this->services()->pause($subscription);
        $this->tick('+12 days');
        $this->tick('+15 days');
        $this->assertSame(0, Event::query()->where('type', 'customer.subscription.trial_will_end')->count());
        $this->assertSame(1, Invoice::query()->where('subscription_id', $subscription->id)->count());

        $this->travelTo($this->at('+20 days'));
        $this->services()->resume($subscription);
        $this->tick('+27 days');
        $this->tick('+27 days +1 hour');
        $this->assertSame(1, Event::query()->where('type', 'customer.subscription.trial_will_end')->count());
        $this->tick('+30 days');

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertSame(3100, $subscription->latestInvoice->total);
        $this->assertEquals($this->at('+30 days'), $subscription->current_period_start);
    }

    public function test_items_changed_while_paused_are_billed_from_the_resume_without_prorations(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+15 days'));
        $item = $subscription->items()->sole();
        $this->services()->update($subscription, ['items' => [['id' => $item->id, 'price' => $this->makePrice(['unit_amount' => 6200])->id]]]);
        $this->assertSame(-2100, $this->pendingCredit($subscription), 'no proration while paused');
        $this->travelTo($this->at('+20 days'));

        $resumed = $this->services()->resume($subscription, ['billing_cycle_anchor' => 'unchanged']);

        // Stub Jan 21 - Feb 1 at the new price: 6200 * 11 / 31 = 2200, minus the 2100 credit for the old price.
        $this->assertSame(100, $resumed->latestInvoice->total);
        $this->assertEquals($this->at('+1 month'), $resumed->current_period_end);
    }

    public function test_a_month_end_anchor_is_a_full_period_for_trials_and_pause_credits(): void
    {
        $this->travelTo($this->at('+30 days')); // Jan 31: the first period ends Feb 28 (28 days for 3100)
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+44 days'));
        $this->assertSame(1550, app(SubscriptionService::class)->pauseCredit($subscription)); // 14 of 28 days

        $this->travelTo($this->start);
        $trial = $this->makeSubscription(
            items: [['price' => $this->makePrice(['unit_amount' => 3100])->id, 'quantity' => 1]],
            options: ['collection_method' => 'charge_automatically', 'trial_period_days' => 30],
        );
        $this->tick('+30 days');
        $this->assertSame(3100, $trial->refresh()->latestInvoice->total); // not prorated as Jan 28 - Feb 28
    }

    public function test_schedule_phases_resume_where_they_were_paused(): void
    {
        $basic = $this->makePrice(['unit_amount' => 3100]);
        $pro = $this->makePrice(['unit_amount' => 9300]);
        $schedule = $this->postJson('/v1/subscription_schedules', [
            'customer' => $this->makeCustomer()->id, 'default_settings' => ['collection_method' => 'charge_automatically'],
            'phases' => [['items' => [['price' => $basic->id]], 'iterations' => 1], ['items' => [['price' => $pro->id]], 'iterations' => 1]],
        ], $this->apiHeaders())->assertOk();
        $subscription = Subscription::query()->findOrFail($schedule->json('subscription'));
        app(InvoiceService::class)->markPaid($subscription->latestInvoice, outOfBand: true);
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription->refresh());
        $this->tick('+2 months +14 days'); // Mar 15, paused for 63 days

        $resumed = $this->services()->resume($subscription);
        $this->tick('+2 months +14 days +1 hour');

        $this->assertSame($basic->id, $subscription->items()->sole()->price_id, 'the 21 days left of phase 1 are still ahead');
        $this->assertSame(1000, $resumed->latestInvoice->total);
        $this->assertEquals($this->at('+3 months +4 days'), SubscriptionSchedule::query()->sole()->phases->first()->end_date); // Feb 1 + 63 days

        app(InvoiceService::class)->markPaid($resumed->latestInvoice, outOfBand: true);
        $this->tick('+3 months +4 days'); // Apr 5: phase 2 starts mid-period
        $this->assertSame($pro->id, $subscription->items()->sole()->price_id);
        $this->assertSame(3000 - 1000, $this->pendingCredit($subscription)); // 10 of 31 days: pro 9300, basic 3100
    }

    public function test_a_trial_resumed_with_a_new_end_gets_a_new_trial_notice(): void
    {
        $subscription = $this->makeSubscription(options: ['collection_method' => 'charge_automatically', 'trial_period_days' => 14]);
        $this->tick('+11 days');
        $this->travelTo($this->at('+12 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+40 days'));

        $this->assertEquals($this->at('+42 days'), $this->services()->resume($subscription)->trial_end);
        $this->tick('+40 days +1 hour');

        $this->assertSame(2, Event::query()->where('type', 'customer.subscription.trial_will_end')->count());
    }

    public function test_cancel_at_period_end_set_while_paused(): void
    {
        $subscription = $this->paidSubscription();
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+2 months'));

        $this->services()->update($subscription, ['cancel_at_period_end' => true]);
        $this->tick('+2 months +1 minute');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->status);
        $this->assertEquals($this->at('+2 months'), $subscription->ended_at, 'not back-dated to the old period end');
        $this->assertSame(-2100, $subscription->customer->refresh()->balance); // the pause credit is kept
    }

    public function test_pause_collection_during_dunning_delays_the_final_action_by_the_paused_time(): void
    {
        $subscription = $this->paidSubscription();
        $this->tick('+1 month');
        $this->tick('+1 month +1 day +1 hour'); // grace over: dunning started Feb 2, final action due Feb 16
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->travelTo($this->at('+1 month +4 days'));
        $this->services()->update($subscription, ['pause_collection' => ['behavior' => 'keep_as_draft']]);

        $this->tick('+1 month +20 days');
        $this->tick('+2 months +9 days');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);

        $this->travelTo($this->at('+2 months +9 days')); // Mar 10: frozen for 33 days, so the final action moves to Mar 21
        $this->services()->update($subscription, ['pause_collection' => null]);
        $this->tick('+2 months +19 days +23 hours');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->tick('+2 months +20 days +1 hour');
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->refresh()->status);
    }

    public function test_a_test_clock_advances_over_a_six_month_pause_without_billing(): void
    {
        $headers = $this->apiHeaders();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $this->start->getTimestamp()], $headers)->assertOk()->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'c@example.com', 'test_clock' => $clock], $headers)->assertOk()->json('id');
        $id = $this->postJson('/v1/subscriptions', [
            'customer' => $customer, 'items' => [['price' => $this->makePrice(['unit_amount' => 3100])->id]], 'payment_behavior' => 'allow_incomplete',
        ], $headers)->assertOk()->json('id');
        $this->postJson('/v1/invoices/'.Subscription::query()->find($id)->latest_invoice_id.'/pay', ['payment_reference' => 'first'], $headers)->assertOk();
        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->at('+10 days')->getTimestamp()], $headers)->assertOk();
        $this->postJson("/v1/subscriptions/{$id}/pause", [], $headers)->assertOk();
        $events = Event::query()->where('type', 'not like', 'test_helpers.%')->count();

        foreach (['+2 months', '+4 months', '+6 months'] as $moment) { // a clock moves at most two intervals at a time
            $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $this->at($moment)->getTimestamp()], $headers)
                ->assertOk()->assertJsonPath('status', 'ready');
        }

        $this->assertSame($events, Event::query()->where('type', 'not like', 'test_helpers.%')->count());
        $resumed = $this->postJson("/v1/subscriptions/{$id}/resume", [], $headers)->assertOk();
        $this->assertSame($this->at('+6 months')->getTimestamp(), $resumed->json('current_period_start'));
        $this->assertSame(1000, Invoice::query()->findOrFail($resumed->json('latest_invoice'))->total);
    }

    public function test_a_coupon_window_that_ran_out_during_the_pause_still_discounts_the_resume_stub(): void
    {
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'repeating', 'duration_in_months' => 1], $this->apiHeaders())->json('id');
        $subscription = $this->paidSubscription(['coupon' => $coupon]); // the coupon ends Feb 1
        $this->travelTo($this->at('+10 days'));
        $this->services()->pause($subscription);
        $this->travelTo($this->at('+2 months +14 days'));

        $resumed = $this->services()->resume($subscription, ['billing_cycle_anchor' => 'unchanged']);

        // Stub Mar 15 - Apr 1 at the discounted 1550: 17 of 31 days = 850, minus the 1050 pause credit.
        $this->assertSame(-200, $resumed->latestInvoice->total);
    }
}
