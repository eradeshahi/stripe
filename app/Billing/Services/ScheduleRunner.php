<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The schedule half of the billing clock. Called by BillingEngine inside an account context, before
 * subscriptions are rolled, so a phase that ends on a period boundary is applied before the renewal invoice.
 */
class ScheduleRunner
{
    /** Phase transitions one schedule may apply in a single run; the rest waits for the next run. */
    private const MAX_STEPS_PER_RUN = 12;

    /** Stripe's fixed lead time for subscription_schedule.expiring. */
    private const EXPIRING_DAYS = 7;

    public function __construct(
        private readonly SchedulePhaseApplier $applier,
        private readonly EventRecorder $events,
        private readonly SubscriptionLifecycle $lifecycle,
    ) {}

    public function advance(): void
    {
        SubscriptionSchedule::query()
            ->where('status', SubscriptionSchedule::NOT_STARTED)
            ->where('start_date', '<=', now())
            ->pluck('id')
            ->each(fn (string $id) => $this->guarded(fn () => $this->activate($id)));

        SubscriptionSchedule::query()
            ->where('status', SubscriptionSchedule::ACTIVE)
            ->pluck('id')
            ->each(fn (string $id) => $this->guarded(function () use ($id): void {
                for ($i = 0; $i < self::MAX_STEPS_PER_RUN && $this->step($id); $i++) {
                    // keep going until the schedule is caught up with the clock
                }
            }));
    }

    /** subscription_schedule.expiring once per end date, when the last phase ends within seven days. */
    public function notifyExpiring(): void
    {
        $horizon = CarbonImmutable::now()->addDays(self::EXPIRING_DAYS);

        SubscriptionSchedule::query()
            ->whereIn('status', [SubscriptionSchedule::NOT_STARTED, SubscriptionSchedule::ACTIVE])
            ->whereHas('phases', fn ($q) => $q->where('end_date', '>', now()))
            ->whereDoesntHave('phases', fn ($q) => $q->where('end_date', '>', $horizon))
            ->pluck('id')
            ->each(fn (string $id) => $this->guarded(fn () => DB::transaction(function () use ($id, $horizon): void {
                $schedule = SubscriptionSchedule::query()->lockForUpdate()->with('phases', 'subscription')->find($id);
                $end = $schedule?->phases->max('end_date');

                if (! $end || ! in_array($schedule->status, [SubscriptionSchedule::NOT_STARTED, SubscriptionSchedule::ACTIVE], true)
                    || $end->lessThanOrEqualTo(now()) || $end->greaterThan($horizon)
                    || $schedule->expiring_notified_for?->equalTo($end)
                    || $schedule->subscription?->status === SubscriptionStatus::Paused) {
                    return;
                }

                $schedule->update(['expiring_notified_for' => $end]);
                $this->events->record('subscription_schedule.expiring', $schedule);
            })));
    }

    /** Starts a not_started schedule: its subscription is created from the first phase. */
    public function activate(string $scheduleId): void
    {
        DB::transaction(function () use ($scheduleId): void {
            $schedule = SubscriptionSchedule::query()->lockForUpdate()->find($scheduleId);

            if ($schedule?->status !== SubscriptionSchedule::NOT_STARTED) {
                return;
            }

            $schedule->load('phases');
            $this->start($schedule);
            $this->events->record('subscription_schedule.updated', $schedule->refresh(), ['status' => SubscriptionSchedule::NOT_STARTED]);
        });
    }

    /** Creates the subscription of the first phase and marks the schedule active. */
    public function start(SubscriptionSchedule $schedule): Subscription
    {
        $subscription = $this->applier->createSubscription($schedule, $schedule->phases->first());

        $schedule->update([
            'status' => SubscriptionSchedule::ACTIVE,
            'subscription_id' => $subscription->id,
            'current_phase_position' => $schedule->phases->first()->position,
        ]);

        $this->applier->syncCancelDate($schedule, $subscription->refresh());

        return $subscription;
    }

    private function step(string $scheduleId): bool
    {
        return DB::transaction(function () use ($scheduleId): bool {
            $schedule = SubscriptionSchedule::query()->lockForUpdate()->find($scheduleId);

            if ($schedule?->status !== SubscriptionSchedule::ACTIVE) {
                return false;
            }

            $subscription = Subscription::query()->lockForUpdate()->findOrFail($schedule->subscription_id);

            if ($subscription->status->isTerminal()) {
                $this->lifecycle->endSchedule($subscription);

                return false;
            }

            // A paused subscription is frozen: its phases wait until it is resumed.
            if ($subscription->status === SubscriptionStatus::Paused) {
                return false;
            }

            $schedule->load('phases');
            $current = $schedule->currentPhase();

            if (! $current || $current->end_date->greaterThan(CarbonImmutable::now())) {
                return false;
            }

            $next = $schedule->phases->firstWhere('position', $current->position + 1);

            if (! $next) {
                $this->complete($schedule, $subscription);

                return false;
            }

            // A subscription that still has to roll periods catches up first, so the phase change lands in the right period.
            if (! in_array($subscription->status, SubscriptionStatus::billable(), true) || $subscription->current_period_end->lessThan($current->end_date)) {
                return false;
            }

            $this->applier->change($subscription, $current, $schedule->default_settings, $next, $schedule->default_settings, $next->proration_behavior, $current->end_date, entering: true);

            $previous = ['current_phase' => ['start_date' => $current->start_date->getTimestamp(), 'end_date' => $current->end_date->getTimestamp()]];
            $schedule->update(['current_phase_position' => $next->position]);
            $this->applier->syncCancelDate($schedule, $subscription->refresh());
            $this->events->record('subscription_schedule.updated', $schedule->refresh(), $previous);

            return true;
        });
    }

    /** The last phase is over: hand the subscription back (release) or let it end (cancel_at is already set). */
    private function complete(SubscriptionSchedule $schedule, Subscription $subscription): void
    {
        $schedule->update(['status' => SubscriptionSchedule::COMPLETED, 'completed_at' => CarbonImmutable::now()]);
        $this->applier->detach($subscription);
        $this->events->record('subscription_schedule.completed', $schedule->refresh(), ['status' => SubscriptionSchedule::ACTIVE]);
    }

    private function guarded(callable $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
