<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\ProrationBehavior;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Period;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * payment_behavior=pending_if_incomplete on a subscription update (Stripe's pending updates).
 *
 * The change is not applied. Its prorations are invoiced and payment is requested; the subscription keeps its items
 * and carries `pending_update` until that invoice is paid (the update is then applied) or the update expires after
 * 23 hours (at the latest at the period end) or the invoice is voided (the update is dropped). Nothing to pay means nothing to wait for: the update
 * is applied straight away.
 */
class PendingUpdateService
{
    public const TTL_HOURS = 23;

    private const ALLOWED = ['items', 'proration_behavior', 'proration_date', 'trial_end', 'payment_behavior'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly ProrationService $prorations,
        private readonly EventRecorder $events,
    ) {}

    /**
     * @param  array<string, mixed>  $params  the update, validated by the controller
     * @return ?Subscription the subscription now holding a pending update; null when nothing needs paying first
     */
    public function request(Subscription $subscription, array $params): ?Subscription
    {
        $invoiceId = null;

        DB::transaction(function () use ($subscription, $params, &$invoiceId): void {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $this->assertSupported($subscription, $params);
            $trialEnd = $params['trial_end'] ?? null;

            if (! isset($params['items']) && $trialEnd === null) {
                return;
            }

            $now = CarbonImmutable::now();
            $trialing = $subscription->status === SubscriptionStatus::Trialing;
            $endsTrialNow = $trialing && $trialEnd === 'now';

            // A trial that stays a trial, or a change inside one, costs nothing.
            if ($trialing && ! $endsTrialNow) {
                return;
            }

            $behavior = ProrationBehavior::tryFrom($params['proration_behavior'] ?? 'create_prorations')
                ?? throw BillingException::invalid('Invalid proration_behavior.', 'proration_behavior');

            $subscription->load('items.price.product');
            $existing = $subscription->items->pluck('id')->all();
            $old = $this->prorations->linesOf($subscription);
            $simulated = isset($params['items']) ? app(SubscriptionService::class)->simulateItems($subscription, $params['items']) : null;
            $new = $simulated['lines'] ?? $old;
            $items = $simulated['items'] ?? $subscription->items;

            // Rows a simulation added do not exist; the invoice and the output must not point at them.
            foreach ($items as $item) {
                in_array($item->id, $existing, true) || $item->id = null;
            }

            $this->assertSameBillingCycle($subscription, $old, $new);

            // The previous pending update is replaced; its invoice goes void.
            $this->discard($subscription);

            if ($behavior !== ProrationBehavior::None && ! $trialing) {
                $at = $this->prorations->date($subscription, isset($params['proration_date']) ? (int) $params['proration_date'] : null);

                is_numeric($trialEnd)
                    ? $this->prorations->creditRemaining($subscription, $old, $at)
                    : $this->prorations->changes($subscription, $old, $new, $at);
            }

            if (! $endsTrialNow && ! $this->invoices->hasPendingItems($subscription)) {
                return;
            }

            $draft = $endsTrialNow
                ? $this->firstPaidInvoice($subscription, $items, $now)
                : $this->invoices->draftForSubscription($subscription, BillingReason::SubscriptionUpdate);

            $before = $subscription->pendingUpdateOutput();
            $subscription->update([
                'pending_update' => [
                    'invoice_id' => $draft->id,
                    'params' => array_intersect_key($params, array_flip(['items', 'trial_end'])),
                    'subscription_items' => $items->map(fn ($item) => [
                        'id' => $item->id,
                        'object' => 'subscription_item',
                        'price' => $item->price_id,
                        'quantity' => $item->quantity,
                        'tax_rates' => $item->tax_rates ?? [],
                    ])->values()->all(),
                    'trial_end' => $endsTrialNow ? $now->getTimestamp() : (is_numeric($trialEnd) ? (int) $trialEnd : null),
                    'skip_invoice' => $endsTrialNow,
                ],
                // Never past the period end: a renewal must not bill the old items and then apply prorations of a period that is over.
                'pending_update_expires_at' => $now->addHours(self::TTL_HOURS)->min($subscription->current_period_end),
                'latest_invoice_id' => $draft->id,
            ]);
            $this->events->record('customer.subscription.updated', $subscription, ['pending_update' => $before]);

            // A zero amount due settles at finalization, which applies the update at once.
            $invoiceId = $this->invoices->finalize($draft)->id;
        });

        if ($invoiceId === null) {
            return null;
        }

        $invoice = Invoice::query()->find($invoiceId);
        $invoice?->isOpen() && $this->invoices->requestPayment($invoice);

        return $subscription->refresh();
    }

    /** The invoice that paid brings the pending update into effect. Called inside the payment's transaction. */
    public function invoicePaid(Invoice $invoice): void
    {
        $subscription = $this->pendingOf($invoice);

        if (! $subscription) {
            return;
        }

        // Past expires_at the update is gone even if the engine has not dropped it yet, as in Stripe; the payment stands.
        if ($subscription->pending_update_expires_at?->lessThanOrEqualTo(now())) {
            $this->discard($subscription, voidInvoice: false);

            return;
        }

        $this->apply($subscription);
    }

    /** A voided invoice drops its pending update (the invoice is already void). */
    public function invoiceVoided(Invoice $invoice): void
    {
        $subscription = $this->pendingOf($invoice);

        $subscription && $this->discard($subscription, voidInvoice: false);
    }

    /** Drops the pending update, if any, and voids its invoice while that is still open and unpaid. */
    public function discard(Subscription $subscription, bool $voidInvoice = true): void
    {
        $pending = $subscription->pending_update;

        if (! $pending) {
            return;
        }

        $visible = $subscription->pendingUpdateOutput();
        $subscription->update(['pending_update' => null, 'pending_update_expires_at' => null]);
        $this->events->record('customer.subscription.pending_update_expired', $subscription, ['pending_update' => $visible]);

        $invoice = $voidInvoice ? Invoice::query()->find($pending['invoice_id'] ?? '') : null;

        if ($invoice?->status === InvoiceStatus::Open && $invoice->amount_paid === 0) {
            $this->invoices->void($invoice);
        }
    }

    /** Engine step: pending updates whose 23 hours are up. */
    /** @param  (callable(string): bool)|null  $owns  the engine shard's filter on subscription ids */
    public function expireDue(?callable $owns = null): void
    {
        Subscription::query()->whereNotNull('pending_update_expires_at')->where('pending_update_expires_at', '<=', now())->pluck('id')
            ->when($owns, fn ($ids) => $ids->filter($owns))
            ->each(function (string $id): void {
                try {
                    DB::transaction(function () use ($id): void {
                        $subscription = Subscription::query()->lockForUpdate()->find($id);

                        if ($subscription?->pending_update_expires_at?->lessThanOrEqualTo(now())) {
                            $this->discard($subscription);
                        }
                    });
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    private function apply(Subscription $subscription): void
    {
        $pending = $subscription->pending_update;
        $visible = $subscription->pendingUpdateOutput();
        $subscription->update(['pending_update' => null, 'pending_update_expires_at' => null]);

        // The prorations are in the paid invoice already, so the update itself must not bill them again.
        $params = ($pending['params'] ?? []) + ['proration_behavior' => 'none'];
        $params['_invoiced'] = (bool) ($pending['skip_invoice'] ?? false);

        // The paid invoice covers the period starting when the trial end was requested, not when it was paid.
        $params['_invoiced'] && $params['_now'] = $pending['trial_end'];

        try {
            DB::transaction(function () use ($subscription, $params): void {
                if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
                    throw BillingException::state('The subscription can no longer be updated.');
                }

                app(SubscriptionService::class)->update($subscription, $params);
            });
        } catch (BillingException|ValidationException) {
            // The world moved on (price archived, subscription ended): the paid invoice stays, the change is dropped.
            $this->events->record('customer.subscription.pending_update_expired', $subscription->refresh(), ['pending_update' => $visible]);

            return;
        }

        $this->events->record('customer.subscription.pending_update_applied', $subscription->refresh(), ['pending_update' => $visible]);
    }

    private function pendingOf(Invoice $invoice): ?Subscription
    {
        if (! $invoice->subscription_id) {
            return null;
        }

        $subscription = Subscription::query()->lockForUpdate()->find($invoice->subscription_id);

        return ($subscription?->pending_update['invoice_id'] ?? null) === $invoice->id ? $subscription : null;
    }

    /** @param  array<string, mixed>  $params */
    private function assertSupported(Subscription $subscription, array $params): void
    {
        foreach (array_keys($params) as $key) {
            if (! in_array($key, self::ALLOWED, true)) {
                throw new BillingException(
                    ':key cannot be updated with payment_behavior=pending_if_incomplete; only items, proration_behavior, proration_date and trial_end can.',
                    param: $key,
                    errorCode: 'parameter_unsupported',
                    replace: ['key' => $key],
                );
            }
        }

        if ($subscription->collection_method !== CollectionMethod::ChargeAutomatically) {
            throw new BillingException('payment_behavior=pending_if_incomplete needs collection_method=charge_automatically.', param: 'payment_behavior', errorCode: 'parameter_unsupported');
        }

        if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true) || $subscription->isCollectionPaused()) {
            throw new BillingException('Only active or trialing subscriptions with collection running can have a pending update.', param: 'payment_behavior', errorCode: 'subscription_not_updatable');
        }
    }

    /**
     * A change of billing interval or from free to paid restarts the cycle and bills a whole new period, which a
     * pending update does not support (as in Stripe).
     *
     * @param  array<string, array{price: Price, quantity: int}>  $old
     * @param  array<string, array{price: Price, quantity: int}>  $new
     */
    private function assertSameBillingCycle(Subscription $subscription, array $old, array $new): void
    {
        $currency = $subscription->currency;
        $free = fn (array $lines) => collect($lines)->every(fn (array $l) => $l['price']->amountForQuantity($l['price']->isMetered() ? 1 : $l['quantity'], $currency) === 0);

        if (! reset($old)['price']->sameIntervalAs(reset($new)['price']) || ($free($old) && ! $free($new))) {
            throw new BillingException('A change of billing interval, or from a free to a paid subscription, restarts the billing cycle and cannot be a pending update.', param: 'items', errorCode: 'parameter_unsupported');
        }
    }

    /** Ending a trial early: the first paid period of the new items is what has to be paid. */
    private function firstPaidInvoice(Subscription $subscription, Collection $items, CarbonImmutable $now): Invoice
    {
        $billing = (clone $subscription)->setRelation('items', $items);
        [$interval, $count] = $billing->interval();

        return $this->invoices->draftForSubscription($billing, BillingReason::SubscriptionUpdate, advance: new Period($now, $interval->add($now, $count)));
    }
}
