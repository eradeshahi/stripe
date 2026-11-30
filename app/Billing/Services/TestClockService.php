<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use App\Models\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class TestClockService
{
    private const MAX_STEPS = 500;

    // Mirrors BillingEngine's trial_will_end lead time.
    private const TRIAL_WILL_END_DAYS = 3;

    public function __construct(
        private readonly EventRecorder $events,
        private readonly BillingEngine $engine,
        private readonly CustomerService $customers,
        private readonly Clock $clock,
        private readonly BillingContext $context,
    ) {}

    public function create(CarbonImmutable $frozenTime, ?string $name): TestClock
    {
        $this->assertTestMode();

        return DB::transaction(function () use ($frozenTime, $name): TestClock {
            $clock = TestClock::create([
                'name' => $name,
                'frozen_time' => $frozenTime,
                'status' => 'ready',
                'deletes_after' => $this->clock->wall()->addDays(30),
            ]);

            $this->events->record('test_helpers.test_clock.created', $clock);

            return $clock;
        });
    }

    /** Resolves the clock a new customer will be attached to and enforces the per-clock customer limit. */
    public function forAttachment(string $id): TestClock
    {
        $this->assertTestMode();

        $clock = TestClock::query()->find($id) ?? throw BillingException::noSuch("No such test clock: ':id'", 'test_clock', replace: ['id' => $id]);

        // Stripe allows 3; one clock running a whole cohort (trials, renewals, dunning) is the point of having them.
        $max = max(1, (int) config('billing.test_clocks.max_customers'));

        if ($clock->customers()->count() >= $max) {
            throw new BillingException('A test clock can have at most :max customers.', param: 'test_clock', errorCode: 'test_clock_limit_exceeded', replace: ['max' => $max]);
        }

        return $clock;
    }

    public function delete(TestClock $clock): void
    {
        DB::transaction(function () use ($clock): void {
            $this->clock->at($clock->frozen_time, function () use ($clock): void {
                $clock->customers()->whereNull('deleted_at')->get()->each(fn (Customer $customer) => $this->customers->delete($customer));
            });

            $this->events->record('test_helpers.test_clock.deleted', $clock);
            $clock->delete();
        });
    }

    /**
     * Replays the clock's customers up to $target, synchronously: jumps from due moment to due moment so
     * every renewal, request and dunning step happens (and is stamped) at its own simulated time.
     */
    public function advance(TestClock $clock, CarbonImmutable $target): TestClock
    {
        $clock = $this->begin($clock, $target);

        try {
            $this->replay($clock, $target);
        } catch (Throwable $e) {
            report($e);

            return DB::transaction(function () use ($clock): TestClock {
                $clock->update(['status' => 'internal_failure', 'advancing_to' => null]);
                $this->events->record('test_helpers.test_clock.internal_failure', $clock);

                return $clock;
            });
        }

        return DB::transaction(function () use ($clock, $target): TestClock {
            $clock->update(['status' => 'ready', 'frozen_time' => $target, 'advancing_to' => null]);
            $this->events->record('test_helpers.test_clock.ready', $clock);
            $this->events->record('test_helpers.test_clock.advanced', $clock);

            return $clock;
        });
    }

    private function begin(TestClock $clock, CarbonImmutable $target): TestClock
    {
        return DB::transaction(function () use ($clock, $target): TestClock {
            $clock = TestClock::query()->lockForUpdate()->findOrFail($clock->id);

            $interrupted = $clock->advanceInterrupted();

            if ($clock->status !== 'ready' && ! $interrupted) {
                throw new BillingException('The test clock is :status and cannot be advanced.', param: 'frozen_time', errorCode: 'test_clock_not_ready', replace: ['status' => $clock->status]);
            }

            // The killed replay may have processed objects up to its own target; never go back behind it.
            if ($interrupted && $clock->advancing_to && $target->lessThan($clock->advancing_to)) {
                throw BillingException::invalid('frozen_time must be at least :time, the target of the interrupted advance.', 'frozen_time', replace: ['time' => $clock->advancing_to->getTimestamp()]);
            }

            if ($target->lessThanOrEqualTo($clock->frozen_time)) {
                throw BillingException::invalid("frozen_time must be after the test clock's current frozen time.", 'frozen_time');
            }

            $limit = $this->furthestTarget($clock);

            if ($target->greaterThan($limit)) {
                throw BillingException::invalid('frozen_time is too far ahead: a clock advances at most two billing intervals of its shortest subscription (two years without subscriptions) at a time; the limit is :limit.', 'frozen_time', replace: ['limit' => $limit->getTimestamp()]);
            }

            $clock->update(['status' => 'advancing', 'advancing_to' => $target]);
            $this->events->record('test_helpers.test_clock.advancing', $clock);

            return $clock;
        });
    }

    private function replay(TestClock $clock, CarbonImmutable $target): void
    {
        $last = null;

        for ($i = 0; $i < self::MAX_STEPS; $i++) {
            $next = $this->nextDue($clock, $last);

            if ($next === null || $next->greaterThan($target)) {
                break;
            }

            $last = $next->max($clock->frozen_time);
            $this->runAt($clock, $last);
        }

        $this->runAt($clock, $target);
    }

    private function runAt(TestClock $clock, CarbonImmutable $time): void
    {
        $this->clock->at($time, fn () => $this->engine->runClock($clock->id));
    }

    /** The earliest moment after $after at which the engine has something to do for this clock. */
    private function nextDue(TestClock $clock, ?CarbonImmutable $after): ?CarbonImmutable
    {
        $customerIds = $clock->customers()->pluck('id');
        $settings = BillingSettings::current();
        $moments = [];
        $upcomingDays = (int) config('billing.collection.upcoming_invoice_days', 7);

        Subscription::query()->whereIn('customer_id', $customerIds)->get()->each(function (Subscription $subscription) use (&$moments, $settings, $upcomingDays): void {
            if (in_array($subscription->status, SubscriptionStatus::billable(), true)) {
                $moments[] = $subscription->current_period_end;
                $moments[] = $subscription->cancel_at;

                if ($upcomingDays >= 1 && ! $subscription->upcoming_invoice_sent_at?->greaterThanOrEqualTo($subscription->current_period_start)) {
                    $moments[] = $subscription->current_period_end->subDays($upcomingDays);
                }

                $moments[] = app(CustomerReminders::class)->renewalReminderAt($subscription, $settings);

                if ($subscription->pause_collection_behavior) {
                    $moments[] = $subscription->pause_collection_resumes_at;
                }

                if ($subscription->status === SubscriptionStatus::Trialing && ! $subscription->trial_will_end_sent_at) {
                    $moments[] = $subscription->trial_end?->subDays(self::TRIAL_WILL_END_DAYS);
                }
            }

            if ($subscription->status === SubscriptionStatus::Incomplete) {
                $moments[] = $subscription->created_at->toImmutable()->addHours($settings->incomplete_expiry_hours);
            }

            // Paused: frozen, except for a scheduled resume or cancellation.
            if ($subscription->status === SubscriptionStatus::Paused) {
                $moments[] = $subscription->pause_resumes_at;
                $moments[] = $subscription->cancel_at;
            }
        });

        SubscriptionSchedule::query()->whereIn('customer_id', $customerIds)
            ->whereIn('status', [SubscriptionSchedule::NOT_STARTED, SubscriptionSchedule::ACTIVE])->with('phases')->get()
            ->each(function (SubscriptionSchedule $schedule) use (&$moments): void {
                $moments[] = $schedule->status === SubscriptionSchedule::NOT_STARTED ? $schedule->start_date : $schedule->currentPhase()?->end_date;
            });

        Invoice::query()->whereIn('customer_id', $customerIds)->whereIn('status', [InvoiceStatus::Draft, InvoiceStatus::Open])->get()
            ->each(function (Invoice $invoice) use (&$moments, $clock): void {
                if ($invoice->status === InvoiceStatus::Draft) {
                    $invoice->auto_advance && $moments[] = $invoice->automatically_finalizes_at;

                    return;
                }

                if ($invoice->dunning_ended_at || $invoice->collection_paused_at) {
                    return;
                }

                // Finalized between advances (e.g. released from unpaid): collection starts at the clock's time.
                if ($invoice->grace_ends_at === null) {
                    $moments[] = $clock->frozen_time;
                }

                $schedule = app(DunningPolicies::class)->settingsFor($invoice->subscription_id ? Subscription::query()->find($invoice->subscription_id) : null);
                $moments[] = $invoice->next_payment_request_at;
                $moments[] = $invoice->access_cutoff_at;
                $moments[] = $invoice->dunning_started_at
                    ? $invoice->dunning_started_at->addDays($schedule->dunning_max_days)
                    : $invoice->grace_ends_at;
            });

        $moments = array_filter($moments, fn ($at) => $at !== null && ($after === null || $at->greaterThan($after)));

        return $moments === [] ? null : min($moments);
    }

    /** Two intervals of the shortest subscription, else two years, counted from the current frozen time. */
    private function furthestTarget(TestClock $clock): CarbonImmutable
    {
        $from = $clock->frozen_time;
        $limits = [];

        Subscription::query()
            ->whereIn('customer_id', $clock->customers()->pluck('id'))
            ->whereNotIn('status', [SubscriptionStatus::Canceled, SubscriptionStatus::IncompleteExpired])
            ->with('items.price')
            ->get()
            ->each(function (Subscription $subscription) use (&$limits, $from): void {
                foreach ($subscription->items as $item) {
                    $price = $item->price;

                    if ($price->recurring_interval !== null) {
                        $limits[] = $price->recurring_interval->add($from, max(1, (int) $price->recurring_interval_count) * 2);
                    }
                }
            });

        return $limits === [] ? $from->addYears(2) : min($limits);
    }

    private function assertTestMode(): void
    {
        if ($this->context->livemode()) {
            throw new BillingException('Test clocks are only available in test mode.', errorCode: 'test_clock_livemode_not_allowed');
        }
    }
}
