<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Jobs\SendCustomerReminder;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Clock;
use App\Models\Account;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Customer reminders no event triggers. Renewal reminders run in every engine pass, so a test clock replays them
 * at the right moment; expiring cards are checked daily, for clock customers at their clock's frozen time.
 */
class CustomerReminders
{
    /** @var list<SubscriptionStatus> */
    public const RENEWING = [SubscriptionStatus::Active, SubscriptionStatus::PastDue];

    public function __construct(
        private readonly InvoicePreviewService $previews,
        private readonly PaymentMethodService $methods,
        private readonly BillingContext $context,
        private readonly Clock $clock,
    ) {}

    /** The period end is a renewal that bills: not trialing, ending or paused. */
    public static function renews(Subscription $subscription): bool
    {
        return in_array($subscription->status, self::RENEWING, true)
            && ! $subscription->cancel_at_period_end
            && $subscription->pause_collection_behavior === null
            && ! ($subscription->cancel_at && $subscription->cancel_at->lessThanOrEqualTo($subscription->current_period_end));
    }

    /**
     * One reminder per period, renewal_reminder_days before it ends. Runs in the engine's context and clock scope.
     *
     * @param  callable(string): bool  $inShard
     */
    public function remindRenewals(callable $inShard): void
    {
        $settings = BillingSettings::current();

        if ($settings->customerEmails()['invoice.upcoming'] !== true) {
            return;
        }

        $days = $settings->renewal_reminder_days;

        Subscription::query()
            ->whereIn('status', self::RENEWING)
            ->where('cancel_at_period_end', false)
            ->whereNull('pause_collection_behavior')
            ->where('current_period_end', '>', now())
            ->where('current_period_end', '<=', now()->addDays($days))
            ->where(fn ($q) => $q->whereNull('renewal_reminder_sent_at')->orWhereColumn('renewal_reminder_sent_at', '<', 'current_period_start'))
            ->pluck('id')->filter($inShard)
            ->each(fn (string $id) => $this->guarded(fn () => $this->remindRenewal($id, $days)));
    }

    /** When the engine has this subscription's next renewal reminder to send (test clock replay). */
    public function renewalReminderAt(Subscription $subscription, BillingSettings $settings): ?CarbonImmutable
    {
        if ($settings->customerEmails()['invoice.upcoming'] !== true || ! self::renews($subscription)
            || $this->remindedThisPeriod($subscription)) {
            return null;
        }

        return $subscription->current_period_end->subDays($settings->renewal_reminder_days);
    }

    /** Every account and mode at the current time, then each test clock's customers at its frozen time. */
    public function remindExpiringCards(): void
    {
        Account::query()->each(function (Account $account): void {
            foreach ([false, true] as $livemode) {
                $this->guarded(fn () => $this->context->runAs($account, $livemode, fn () => $this->expiringCards(null)));
            }
        });

        TestClock::withoutGlobalScopes()->each(function (TestClock $clock): void {
            $account = Account::query()->find($clock->account_id);

            $account && $this->guarded(fn () => $this->context->runAs($account, false,
                fn () => $this->clock->at($clock->frozen_time, fn () => $this->expiringCards($clock->id))));
        });
    }

    private function remindRenewal(string $id, int $days): void
    {
        DB::transaction(function () use ($id, $days): void {
            $subscription = Subscription::query()->lockForUpdate()->find($id);

            if (! $subscription || ! self::renews($subscription) || $this->remindedThisPeriod($subscription)
                || $subscription->current_period_end->lessThanOrEqualTo(now())
                || $subscription->current_period_end->greaterThan(now()->addDays($days))) {
                return;
            }

            $email = Customer::query()->whereKey($subscription->customer_id)->value('email');
            $preview = filter_var($email, FILTER_VALIDATE_EMAIL) ? $this->previews->preview(['subscription' => $subscription->id]) : null;
            $subscription->update(['renewal_reminder_sent_at' => now()]);

            if (! $preview || $preview->amount_due <= 0) {
                return;
            }

            $renewsAt = $subscription->current_period_end->getTimestamp();

            SendCustomerReminder::dispatch(
                'invoice.upcoming', $subscription->account_id, (bool) $subscription->livemode, $subscription->id,
                CustomerNotifier::dedupeKey('invoice.upcoming', $subscription->id, (string) $renewsAt),
                ['amount' => $preview->amount_due, 'currency' => $preview->currency, 'renews_at' => $renewsAt],
            )->afterCommit();
        });
    }

    private function remindedThisPeriod(Subscription $subscription): bool
    {
        return (bool) $subscription->renewal_reminder_sent_at?->greaterThanOrEqualTo($subscription->current_period_start);
    }

    /** Cards that expire at the end of next month and that a live subscription of their customer is charged to. */
    private function expiringCards(?string $clockId): void
    {
        if (BillingSettings::current()->customerEmails()['payment_method.card_expiring'] !== true) {
            return;
        }

        $expiry = now()->toImmutable()->startOfMonth()->addMonthNoOverflow();
        $customers = fn ($q) => $q->select('id')->from('customers')->whereNull('deleted_at')
            ->when($clockId, fn ($q) => $q->where('test_clock_id', $clockId), fn ($q) => $q->whereNull('test_clock_id'));

        PaymentMethod::query()->where('type', 'card')->whereNull('detached_at')->whereIn('customer_id', $customers)
            ->lazyById(500)
            ->filter(fn (PaymentMethod $method) => (int) ($method->card['exp_month'] ?? 0) === $expiry->month && (int) ($method->card['exp_year'] ?? 0) === $expiry->year)
            ->each(fn (PaymentMethod $method) => $this->guarded(fn () => $this->remindCard($method, $expiry)));
    }

    private function remindCard(PaymentMethod $method, CarbonImmutable $expiry): void
    {
        $key = CustomerNotifier::dedupeKey('payment_method.card_expiring', $method->id, $expiry->format('Y-m'));

        if (CustomerNotifier::sent($key)) {
            return;
        }

        $charged = Subscription::query()->where('customer_id', $method->customer_id)
            ->whereIn('status', SubscriptionStatus::billable())->get()
            ->contains(fn (Subscription $subscription) => $this->methods->forSubscription($subscription)?->id === $method->id);

        if ($charged) {
            SendCustomerReminder::dispatch(
                'payment_method.card_expiring', $method->account_id, (bool) $method->livemode, $method->id, $key,
                ['exp_month' => $expiry->month, 'exp_year' => $expiry->year],
            );
        }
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
