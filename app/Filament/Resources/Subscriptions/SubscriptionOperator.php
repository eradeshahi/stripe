<?php

namespace App\Filament\Resources\Subscriptions;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\AuditLogger;
use App\Billing\Services\DiscountService;
use App\Billing\Services\InvoicePreviewService;
use App\Billing\Services\ScheduleManager;
use App\Billing\Services\SubscriptionService;
use App\Billing\Support\LocalDate;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonInterface;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** The only door from the subscription screens into the billing services: authorizes, audits and reports errors. */
final class SubscriptionOperator
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly InvoicePreviewService $previews,
        private readonly AuditLogger $audit,
        private readonly DiscountService $discounts,
        private readonly ScheduleManager $schedules,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $options  see SubscriptionService::create()
     */
    public function create(Customer $customer, array $items, array $options): ?Subscription
    {
        abort_unless(Gate::allows('billing.write'), 403);

        try {
            $subscription = $this->subscriptions->create($customer, $items, $options);
        } catch (BillingException $e) {
            Notification::make()->danger()->title($e->dashboardMessage())->send();

            return null;
        }

        $this->audit->record('subscription.created', $subscription, null, $this->snapshot($subscription));
        Notification::make()->success()->title(__('Subscription created'))->send();

        return $subscription;
    }

    public function endTrialNow(Subscription $subscription): bool
    {
        return $this->mutate('trial_ended', $subscription, 'Trial ended', function (Subscription $s) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, ['trial_end' => 'now']);
        });
    }

    public function cancelAt(Subscription $subscription, CarbonInterface $at, ?string $feedback = null, ?string $comment = null): bool
    {
        $details = array_filter(['feedback' => $feedback, 'comment' => $comment]);

        return $this->mutate('cancel_scheduled', $subscription, __('Cancellation scheduled for :date', ['date' => LocalDate::format($at, 'j M Y H:i')]), function (Subscription $s) use ($at, $details) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, array_filter([
                'cancel_at' => $at->getTimestamp(),
                'cancel_at_period_end' => false,
                'cancellation_details' => $details ?: null,
            ], fn ($v) => $v !== null));
        });
    }

    public function applyDiscount(Subscription $subscription, ?string $coupon, ?string $promotionCode): bool
    {
        return $this->mutate('discount_applied', $subscription, 'Discount applied', function (Subscription $s) use ($coupon, $promotionCode) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, array_filter(['coupon' => $coupon, 'promotion_code' => $promotionCode]));
        });
    }

    public function removeDiscount(Subscription $subscription): bool
    {
        return $this->mutate('discount_removed', $subscription, 'Discount removed', function (Subscription $s) {
            $this->assertNotManagedBySchedule($s);
            $this->discounts->removeSubscriptionDiscounts($s);

            return $s->refresh();
        });
    }

    public function addItem(Subscription $subscription, string $priceId, ?int $quantity, string $proration): bool
    {
        return $this->mutate('item_added', $subscription, 'Item added', function (Subscription $s) use ($priceId, $quantity, $proration) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, [
                'items' => [array_filter(['price' => $priceId, 'quantity' => $quantity], fn ($v) => $v !== null)],
                'proration_behavior' => $proration,
            ]);
        });
    }

    public function removeItem(Subscription $subscription, string $itemId, string $proration): bool
    {
        return $this->mutate('item_removed', $subscription, 'Item removed', function (Subscription $s) use ($itemId, $proration) {
            $this->assertNotManagedBySchedule($s);

            if ($s->items()->count() < 2) {
                throw new BillingException('A subscription needs at least one item; cancel it instead.', param: 'items', errorCode: 'parameter_invalid');
            }

            return $this->subscriptions->update($s, ['items' => [['id' => $itemId, 'deleted' => true]], 'proration_behavior' => $proration]);
        });
    }

    /** @param  array<string, string>  $metadata  the complete new set; keys missing from it are removed */
    public function updateMetadata(Subscription $subscription, array $metadata): bool
    {
        return $this->mutate('metadata_updated', $subscription, 'Metadata saved', function (Subscription $s) use ($metadata) {
            $removed = array_fill_keys(array_diff(array_keys((array) $s->metadata), array_keys($metadata)), null);

            return $this->subscriptions->update($s, ['metadata' => $metadata + $removed]);
        });
    }

    /** @param  ?array{amount_gte: int, reset_billing_cycle_anchor: bool}  $thresholds  null removes the thresholds */
    public function setBillingThresholds(Subscription $subscription, ?array $thresholds): bool
    {
        return $this->mutate('billing_thresholds_updated', $subscription, $thresholds ? 'Billing threshold saved' : 'Billing threshold removed', function (Subscription $s) use ($thresholds) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, ['billing_thresholds' => $thresholds]);
        });
    }

    public function createSchedule(Subscription $subscription): ?SubscriptionSchedule
    {
        $schedule = null;

        $this->mutate('schedule_created', $subscription, 'Schedule created', function (Subscription $s) use (&$schedule) {
            $schedule = $this->schedules->fromSubscription($s);

            return $s->refresh();
        });

        return $schedule;
    }

    public function cancelNow(Subscription $subscription, bool $invoiceNow, bool $prorate, ?string $feedback, ?string $comment): bool
    {
        $details = array_filter(['feedback' => $feedback, 'comment' => $comment]);

        return $this->mutate('canceled', $subscription, 'Subscription canceled', fn (Subscription $s) => $this->subscriptions->cancel(
            $s,
            invoiceNow: $invoiceNow,
            prorate: $prorate && $invoiceNow,
            details: $details ?: null,
        ));
    }

    public function cancelAtPeriodEnd(Subscription $subscription, ?string $feedback, ?string $comment): bool
    {
        $details = array_filter(['feedback' => $feedback, 'comment' => $comment]);

        return $this->mutate('cancel_scheduled', $subscription, __('Cancellation scheduled for the end of the period'), function (Subscription $s) use ($details) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->cancel($s, atPeriodEnd: true, details: $details ?: null);
        });
    }

    public function keepSubscription(Subscription $subscription): bool
    {
        return $this->mutate('cancel_unscheduled', $subscription, 'Scheduled cancellation removed', function (Subscription $s) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->reactivate($s);
        });
    }

    public function pauseCollection(Subscription $subscription, string $behavior, ?CarbonInterface $resumesAt): bool
    {
        return $this->mutate('collection_paused', $subscription, 'Payment collection paused', function (Subscription $s) use ($behavior, $resumesAt) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, ['pause_collection' => array_filter([
                'behavior' => $behavior,
                'resumes_at' => $resumesAt?->getTimestamp(),
            ])]);
        });
    }

    public function resumeCollection(Subscription $subscription): bool
    {
        return $this->mutate('collection_resumed', $subscription, 'Payment collection resumed', function (Subscription $s) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, ['pause_collection' => null]);
        });
    }

    public function pause(Subscription $subscription, bool $credit = true, ?CarbonInterface $resumesAt = null): bool
    {
        return $this->mutate('paused', $subscription, 'Subscription paused', function (Subscription $s) use ($credit, $resumesAt) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->pause($s, array_filter([
                'proration_behavior' => $credit ? 'create_prorations' : 'none',
                'resumes_at' => $resumesAt?->getTimestamp(),
            ]));
        });
    }

    /** The credit pausing now would create (minor units). */
    public function pauseCredit(Subscription $subscription): int
    {
        return $this->subscriptions->pauseCredit($subscription);
    }

    /** @return array{amount: int, credit: int} the licensed price of a new period and the pending pause credit */
    public function resumePreview(Subscription $subscription): array
    {
        return [
            'amount' => (int) $subscription->items->sum(fn ($item) => $item->price->isMetered() ? 0 : $item->price->amountForQuantity((int) $item->quantity)),
            'credit' => (int) -InvoiceItem::query()->where('subscription_id', $subscription->id)->whereNull('invoice_id')
                ->where('proration', true)->where('amount', '<', 0)->sum('amount'),
        ];
    }

    public function resumePaused(Subscription $subscription): bool
    {
        return $this->mutate('resumed', $subscription, 'Subscription resumed', fn (Subscription $s) => $this->subscriptions->resume($s));
    }

    public function changeItem(Subscription $subscription, string $itemId, string $priceId, ?int $quantity, string $proration): bool
    {
        return $this->mutate('item_changed', $subscription, 'Subscription updated', function (Subscription $s) use ($itemId, $priceId, $quantity, $proration) {
            $this->assertNotManagedBySchedule($s);

            return $this->subscriptions->update($s, $this->changeParams($s, $itemId, $priceId, $quantity, $proration));
        });
    }

    /**
     * Applies the change inside a transaction that is always rolled back (no rows, no events, no webhooks)
     * and reads the resulting upcoming invoice, proration lines included.
     *
     * @return array<string, mixed>
     */
    public function previewChange(Subscription $subscription, string $itemId, string $priceId, ?int $quantity, string $proration): array
    {
        DB::beginTransaction();

        try {
            $copy = Subscription::query()->findOrFail($subscription->getKey());
            $this->assertNotManagedBySchedule($copy);
            $this->subscriptions->update($copy, $this->changeParams($copy, $itemId, $priceId, $quantity, $proration === 'none' ? 'none' : 'create_prorations'));

            return $this->summarize($this->previews->preview(['subscription' => $subscription->getKey()]));
        } catch (BillingException $e) {
            return ['error' => $e->dashboardMessage()];
        } finally {
            DB::rollBack();
        }
    }

    /** @return array<string, mixed> */
    public function upcoming(Subscription $subscription): array
    {
        try {
            return $this->summarize($this->previews->preview(['subscription' => $subscription->getKey()]));
        } catch (BillingException $e) {
            return ['error' => $e->dashboardMessage()];
        }
    }

    /**
     * Events about the subscription itself and about its invoices, newest first.
     *
     * @return Collection<int, Event>
     */
    public function timeline(Subscription $subscription, int $limit = 50): Collection
    {
        $ids = Invoice::query()->where('subscription_id', $subscription->getKey())->pluck('id')->push($subscription->getKey());

        return Event::query()->whereIn('object_id', $ids)->latest('created_at')->latest('id')->limit($limit)->get();
    }

    /** @return array<string, mixed> */
    private function changeParams(Subscription $subscription, string $itemId, string $priceId, ?int $quantity, string $proration): array
    {
        $item = $subscription->items()->with('price')->findOrFail($itemId);
        $change = ['id' => $item->id, 'price' => $priceId];

        if ($quantity !== null && ! $item->price->isMetered()) {
            $change['quantity'] = $quantity;
        }

        return ['items' => [$change], 'proration_behavior' => $proration];
    }

    private function assertNotManagedBySchedule(Subscription $subscription): void
    {
        if ($subscription->schedule_id) {
            throw new BillingException('This subscription is managed by schedule :id; change the schedule instead.', errorCode: 'subscription_managed_by_schedule', replace: ['id' => $subscription->schedule_id]);
        }
    }

    /** @param  Closure(Subscription): Subscription  $change */
    private function mutate(string $action, Subscription $subscription, string $success, Closure $change): bool
    {
        abort_unless(Gate::allows('billing.write'), 403);

        $subscription = Subscription::query()->findOrFail($subscription->getKey());
        $before = $this->snapshot($subscription);

        try {
            $updated = $change($subscription);
        } catch (BillingException $e) {
            Notification::make()->danger()->title($e->dashboardMessage())->send();

            return false;
        }

        $this->audit->record("subscription.{$action}", $updated, $before, $this->snapshot($updated));
        Notification::make()->success()->title(__($success))->send();

        return true;
    }

    /** @return array<string, mixed> */
    private function snapshot(Subscription $subscription): array
    {
        $subscription->load('items');

        return [
            'status' => $subscription->status->value,
            'cancel_at_period_end' => $subscription->cancel_at_period_end,
            'cancel_at' => $subscription->cancel_at?->toIso8601String(),
            'trial_end' => $subscription->trial_end?->toIso8601String(),
            'metadata' => $subscription->metadata,
            'billing_thresholds' => $subscription->billing_thresholds,
            'pause_collection' => $subscription->pauseCollection(),
            'items' => $subscription->items->map(fn ($i) => ['id' => $i->id, 'price' => $i->price_id, 'quantity' => $i->quantity])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function summarize(Invoice $invoice): array
    {
        $lines = $invoice->lines->map(fn ($l) => [
            'description' => $l->description,
            'amount' => (int) $l->amount,
            'proration' => (bool) $l->proration,
        ])->values()->all();

        return [
            'currency' => $invoice->currency,
            'lines' => $lines,
            'prorations' => array_sum(array_column(array_filter($lines, fn ($l) => $l['proration']), 'amount')),
            'subtotal' => (int) $invoice->subtotal,
            'discount' => (int) $invoice->total_discount_amount,
            'credits' => (int) array_sum(array_column($invoice->total_pretax_credit_amounts ?? [], 'amount')),
            'tax' => (int) $invoice->tax,
            'total' => (int) $invoice->total,
            'amount_due' => (int) $invoice->amount_due,
            'period_end' => $invoice->period_end,
        ];
    }
}
