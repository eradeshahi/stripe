<?php

namespace App\Models;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\PaymentMethodService;
use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Unguarded]
class Subscription extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'sub';

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'collection_method' => CollectionMethod::class,
            'days_until_due' => 'integer',
            'billing_cycle_anchor' => 'immutable_datetime',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'trial_start' => 'immutable_datetime',
            'trial_end' => 'immutable_datetime',
            'cancel_at_period_end' => 'boolean',
            'cancel_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'start_date' => 'immutable_datetime',
            'default_tax_rates' => 'array',
            'cancellation_details' => 'array',
            'pause_collection_resumes_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'pause_resumes_at' => 'immutable_datetime',
            'trial_settings' => 'array',
            'billing_cycle_anchor_config' => 'array',
            'billing_thresholds' => 'array',
            'incomplete_expires_at' => 'immutable_datetime',
            'trial_will_end_sent_at' => 'immutable_datetime',
            'upcoming_invoice_sent_at' => 'immutable_datetime',
            'renewal_reminder_sent_at' => 'immutable_datetime',
            'metadata' => 'array',
            'automatic_tax_enabled' => 'boolean',
            'pending_update' => 'array',
            'pending_update_expires_at' => 'immutable_datetime',
            'access_suspended_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(SubscriptionItem::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class);
    }

    public function latestInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'latest_invoice_id');
    }

    /**
     * All items share one interval (enforced on create/update), so any item's price defines it.
     *
     * @return array{RecurringInterval, int}
     */
    public function interval(): array
    {
        $price = $this->items->first()->price;

        return [$price->recurring_interval, $price->recurring_interval_count];
    }

    /**
     * The first anchor-aligned period boundary strictly after $after. A future anchor (stub period) is itself
     * the first boundary.
     */
    public function nextPeriodEnd(CarbonImmutable $after): CarbonImmutable
    {
        if ($this->billing_cycle_anchor->greaterThan($after)) {
            return $this->billing_cycle_anchor;
        }

        [$interval, $count] = $this->interval();
        $dayOfMonth = $this->billing_cycle_anchor_config['day_of_month'] ?? null;

        for ($n = 1; ; $n++) {
            $end = $dayOfMonth !== null && in_array($interval, [RecurringInterval::Month, RecurringInterval::Year], true)
                ? $this->configuredBoundary($interval->add($this->billing_cycle_anchor->startOfMonth(), $count * $n), (int) $dayOfMonth)
                : $interval->add($this->billing_cycle_anchor, $count * $n);

            if ($end->greaterThan($after)) {
                return $end;
            }
        }
    }

    /** Keeps the configured day of month (clamped to the month length) so Feb 28 does not drag later periods to the 28th. */
    private function configuredBoundary(CarbonImmutable $monthStart, int $dayOfMonth): CarbonImmutable
    {
        return $monthStart->setDate($monthStart->year, $monthStart->month, min($dayOfMonth, $monthStart->daysInMonth))
            ->setTime($this->billing_cycle_anchor->hour, $this->billing_cycle_anchor->minute, $this->billing_cycle_anchor->second);
    }

    /** The invoice of a pending update decides whether the update applies, never the subscription's status. */
    public function awaitsPendingUpdatePayment(Invoice $invoice): bool
    {
        return ($this->pending_update['invoice_id'] ?? null) === $invoice->id;
    }

    /** @return array<string, mixed>|null the pending update as the API shows it (internal bookkeeping left out) */
    public function pendingUpdateOutput(): ?array
    {
        $pending = $this->pending_update;

        return $pending ? [
            'billing_cycle_anchor' => null,
            'expires_at' => $this->pending_update_expires_at?->getTimestamp(),
            'subscription_items' => $pending['subscription_items'] ?? [],
            'trial_end' => $pending['trial_end'] ?? null,
            'trial_from_plan' => null,
        ] : null;
    }

    public function isCollectionPaused(): bool
    {
        return $this->pause_collection_behavior !== null;
    }

    /** Paused (full freeze) or pause_collection set: no payment requests or dunning on its open invoices. */
    public function isCollectionFrozen(): bool
    {
        return $this->status === SubscriptionStatus::Paused || $this->isCollectionPaused();
    }

    /** @return array{behavior: string, resumes_at: ?int}|null */
    public function pauseCollection(): ?array
    {
        return $this->isCollectionPaused()
            ? ['behavior' => $this->pause_collection_behavior, 'resumes_at' => $this->pause_collection_resumes_at?->getTimestamp()]
            : null;
    }

    /** What the engine does at trial end when no payment method is on file: create_invoice | cancel | pause. */
    public function missingPaymentMethodBehavior(): string
    {
        return $this->trial_settings['end_behavior']['missing_payment_method'] ?? 'create_invoice';
    }

    public function hasPaymentMethod(): bool
    {
        return app(PaymentMethodService::class)->forSubscription($this) !== null;
    }

    /** The moment the engine must end this subscription: cancel_at (also set by cancel_at_period_end) or period end. */
    public function scheduledCancelAt(): ?CarbonImmutable
    {
        return $this->cancel_at ?? ($this->cancel_at_period_end ? $this->current_period_end : null);
    }
}
