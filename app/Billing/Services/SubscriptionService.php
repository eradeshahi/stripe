<?php

namespace App\Billing\Services;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\CouponDuration;
use App\Billing\Enums\ProrationBehavior;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Period;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\InvoiceItem;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use App\Models\UsageRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly SubscriptionLifecycle $lifecycle,
        private readonly EventRecorder $events,
    ) {}

    /**
     * @param  list<array{price: string, quantity?: int|null}>  $items
     * @param  array{collection_method?: string, days_until_due?: int, trial_period_days?: int, trial_end?: int,
     *               coupon?: string, payment_behavior?: string, metadata?: array<string, string>}  $options
     *
     * payment_behavior:
     *   default_incomplete (default) - the subscription stays "incomplete" until its first invoice is paid.
     *   allow_incomplete             - a send_invoice subscription is "active" as soon as its invoice is open.
     */
    public function create(Customer $customer, array $items, array $options = []): Subscription
    {
        $lines = $this->resolveNewItems($items);
        $currency = $lines[0]['price']->currency;
        $this->assertCurrency($customer, $currency);

        $method = CollectionMethod::from($options['collection_method'] ?? CollectionMethod::ChargeAutomatically->value);
        $now = CarbonImmutable::now();
        $trialEnd = $this->trialEnd($options, $now);
        $coupon = isset($options['coupon']) ? $this->redeemableCoupon($options['coupon']) : null;

        return DB::transaction(function () use ($customer, $lines, $currency, $method, $now, $trialEnd, $coupon, $options): Subscription {
            if (! $customer->currency) {
                $customer->update(['currency' => $currency]);
            }

            $subscription = Subscription::create([
                'customer_id' => $customer->id,
                'status' => $trialEnd ? SubscriptionStatus::Trialing : SubscriptionStatus::Incomplete,
                'collection_method' => $method,
                'days_until_due' => $method === CollectionMethod::SendInvoice
                    ? ($options['days_until_due'] ?? config('billing.default_days_until_due'))
                    : null,
                'currency' => $currency,
                'billing_cycle_anchor' => $trialEnd ?? $now,
                'current_period_start' => $now,
                'current_period_end' => $trialEnd ?? $now,
                'trial_start' => $trialEnd ? $now : null,
                'trial_end' => $trialEnd,
                'metadata' => $options['metadata'] ?? null,
            ]);

            foreach ($lines as $line) {
                $subscription->items()->create(['price_id' => $line['price']->id, 'quantity' => $line['quantity']]);
            }

            $subscription->load('items.price.product');

            if (! $trialEnd) {
                $subscription->update(['current_period_end' => $subscription->nextPeriodEnd($now)]);
            }

            if ($coupon) {
                $this->redeem($coupon, $subscription);
            }

            $this->events->record('customer.subscription.created', $subscription);

            $invoice = $this->invoices->finalize($this->invoices->draftForSubscription(
                $subscription,
                BillingReason::SubscriptionCreate,
                advance: new Period($now, $subscription->current_period_end),
                trial: $trialEnd !== null,
            ));

            $subscription->update(['latest_invoice_id' => $invoice->id]);

            if ($invoice->isOpen()) {
                if ($method === CollectionMethod::ChargeAutomatically) {
                    $this->payments->collectOffSession($invoice);
                } elseif (($options['payment_behavior'] ?? 'default_incomplete') === 'allow_incomplete') {
                    $this->lifecycle->transition($subscription, SubscriptionStatus::Active);
                }
            }

            return $subscription->refresh();
        });
    }

    /**
     * Add, change or remove items. Licensed changes mid-period are prorated to the second.
     *
     * @param  list<array{id?: string, price?: string, quantity?: int|null, deleted?: bool}>  $changes
     */
    public function updateItems(Subscription $subscription, array $changes, ProrationBehavior $behavior): Subscription
    {
        $this->assertNotEnded($subscription);
        $subscription->load('items.price.product');

        $now = CarbonImmutable::now();
        $fraction = (new Period($subscription->current_period_start, $subscription->current_period_end))->remainingFraction($now);
        $prorate = $behavior !== ProrationBehavior::None && $subscription->status !== SubscriptionStatus::Trialing && $fraction > 0;
        $reference = $subscription->items->first()->price;

        return DB::transaction(function () use ($subscription, $changes, $behavior, $now, $fraction, $prorate, $reference): Subscription {
            $previous = $subscription->items->map(fn (SubscriptionItem $i) => ['id' => $i->id, 'price' => $i->price_id, 'quantity' => $i->quantity])->all();

            foreach ($changes as $change) {
                $item = isset($change['id']) ? $subscription->items->firstWhere('id', $change['id']) : null;

                if (isset($change['id']) && ! $item) {
                    throw BillingException::invalid("No such subscription item: {$change['id']}", 'items');
                }

                if ($item && ($change['deleted'] ?? false)) {
                    if ($item->price->isMetered()) {
                        throw BillingException::invalid('Metered items cannot be removed mid-period yet.', 'items');
                    }

                    if ($prorate) {
                        $this->prorationItem($subscription, $item->price, $item->quantity, $fraction, $now, credit: true);
                    }

                    $item->delete();

                    continue;
                }

                $price = isset($change['price']) ? $this->recurringPrice($change['price']) : $item?->price;

                if (! $price) {
                    throw BillingException::invalid('Each new item needs a price.', 'items');
                }

                $this->assertCompatible($reference, $price);
                $quantity = $price->isMetered() ? null : (int) ($change['quantity'] ?? $item?->quantity ?? 1);

                if ($item) {
                    if ($item->price->isMetered() !== $price->isMetered()) {
                        throw BillingException::invalid('An item cannot switch between metered and licensed prices.', 'items');
                    }

                    if ($item->price_id === $price->id && $item->quantity === $quantity) {
                        continue;
                    }

                    if ($prorate && ! $price->isMetered()) {
                        $this->prorationItem($subscription, $item->price, $item->quantity, $fraction, $now, credit: true);
                        $this->prorationItem($subscription, $price, $quantity, $fraction, $now, credit: false);
                    }

                    $item->update(['price_id' => $price->id, 'quantity' => $quantity]);
                } else {
                    if ($subscription->items()->where('price_id', $price->id)->exists()) {
                        throw BillingException::invalid("Price {$price->id} is already on this subscription.", 'items');
                    }

                    $subscription->items()->create(['price_id' => $price->id, 'quantity' => $quantity]);

                    if ($prorate && ! $price->isMetered()) {
                        $this->prorationItem($subscription, $price, $quantity, $fraction, $now, credit: false);
                    }
                }
            }

            $subscription->unsetRelation('items')->load('items.price.product');

            if ($subscription->items->isEmpty()) {
                throw BillingException::invalid('A subscription needs at least one item; cancel it instead.', 'items');
            }

            $this->events->record('customer.subscription.updated', $subscription, ['items' => $previous]);

            if ($behavior === ProrationBehavior::AlwaysInvoice && $this->invoices->hasPendingItems($subscription)) {
                $invoice = $this->invoices->finalize($this->invoices->draftForSubscription($subscription, BillingReason::SubscriptionUpdate));
                $subscription->update(['latest_invoice_id' => $invoice->id]);

                if ($invoice->isOpen() && $subscription->collection_method === CollectionMethod::ChargeAutomatically) {
                    $this->payments->collectOffSession($invoice);
                }
            }

            return $subscription->refresh();
        });
    }

    /**
     * @param  bool  $invoiceNow  bill unbilled usage and pending prorations in a final invoice
     * @param  bool  $prorate  credit the unused part of the current period to the customer's balance
     */
    public function cancel(Subscription $subscription, bool $atPeriodEnd = false, bool $invoiceNow = false, bool $prorate = false): Subscription
    {
        $this->assertNotEnded($subscription);

        if ($atPeriodEnd) {
            $this->lifecycle->transition($subscription, $subscription->status, [
                'cancel_at_period_end' => true,
                'canceled_at' => now(),
            ]);

            return $subscription->refresh();
        }

        return DB::transaction(function () use ($subscription, $invoiceNow, $prorate): Subscription {
            $now = CarbonImmutable::now();
            $subscription->load('items.price.product');
            $period = new Period($subscription->current_period_start, $subscription->current_period_end);

            if ($prorate && $subscription->status !== SubscriptionStatus::Trialing) {
                foreach ($subscription->items->reject(fn (SubscriptionItem $i) => $i->price->isMetered()) as $item) {
                    $this->prorationItem($subscription, $item->price, $item->quantity, $period->remainingFraction($now), $now, credit: true);
                }
            }

            if ($invoiceNow) {
                $invoice = $this->invoices->finalize($this->invoices->draftForSubscription(
                    $subscription,
                    BillingReason::SubscriptionUpdate,
                    arrears: new Period($subscription->current_period_start, $now),
                ));
                $subscription->update(['latest_invoice_id' => $invoice->id]);
            }

            $this->lifecycle->end($subscription, $now);

            return $subscription->refresh();
        });
    }

    /**
     * Undo a scheduled cancel_at_period_end.
     */
    public function reactivate(Subscription $subscription): Subscription
    {
        if (! $subscription->cancel_at_period_end || $subscription->status->isTerminal()) {
            throw BillingException::state('Only subscriptions scheduled to cancel can be reactivated.');
        }

        $this->lifecycle->transition($subscription, $subscription->status, [
            'cancel_at_period_end' => false,
            'canceled_at' => null,
        ]);

        return $subscription->refresh();
    }

    public function recordUsage(SubscriptionItem $item, int $quantity, ?CarbonImmutable $timestamp, string $action, ?string $idempotencyKey): UsageRecord
    {
        if ($idempotencyKey && $existing = UsageRecord::query()->where('idempotency_key', $idempotencyKey)->first()) {
            return $existing;
        }

        $subscription = $item->subscription;

        if (! $item->price->isMetered()) {
            throw BillingException::invalid('Usage can only be reported for metered prices.');
        }

        if (! in_array($subscription->status, SubscriptionStatus::billable(), true)) {
            throw BillingException::state('Usage can only be reported for live subscriptions.');
        }

        $timestamp ??= CarbonImmutable::now();

        if ($timestamp->lessThan($subscription->current_period_start) || $timestamp->greaterThan(now()->addMinutes(5))) {
            throw BillingException::invalid('The usage timestamp must fall within the current billing period.', 'timestamp');
        }

        return $item->usageRecords()->create([
            'quantity' => $quantity,
            'action' => $action,
            'timestamp' => $timestamp,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function prorationItem(Subscription $subscription, Price $price, int $quantity, float $fraction, CarbonImmutable $now, bool $credit): void
    {
        $amount = (int) round($price->unit_amount * $quantity * $fraction) * ($credit ? -1 : 1);

        InvoiceItem::create([
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'price_id' => $price->id,
            'description' => ($credit ? 'Unused time on ' : 'Remaining time on ')."{$quantity} × {$price->product->name}",
            'quantity' => 1,
            'unit_amount' => $amount,
            'amount' => $amount,
            'currency' => $subscription->currency,
            'proration' => true,
            'period_start' => $now,
            'period_end' => $subscription->current_period_end,
        ]);
    }

    /**
     * @param  list<array{price: string, quantity?: int|null}>  $items
     * @return list<array{price: Price, quantity: int|null}>
     */
    private function resolveNewItems(array $items): array
    {
        if ($items === []) {
            throw BillingException::invalid('A subscription needs at least one item.', 'items');
        }

        $lines = [];

        foreach ($items as $item) {
            $price = $this->recurringPrice($item['price']);
            if ($lines !== []) {
                $this->assertCompatible($lines[0]['price'], $price);
            }

            if (collect($lines)->contains(fn ($line) => $line['price']->id === $price->id)) {
                throw BillingException::invalid("Price {$price->id} appears twice.", 'items');
            }

            $lines[] = ['price' => $price, 'quantity' => $price->isMetered() ? null : (int) ($item['quantity'] ?? 1)];
        }

        return $lines;
    }

    private function recurringPrice(string $id): Price
    {
        $price = Price::query()->with('product')->find($id);

        if (! $price || ! $price->active || ! $price->isRecurring()) {
            throw BillingException::invalid("No such active recurring price: {$id}", 'items');
        }

        return $price;
    }

    private function assertCompatible(Price $reference, Price $price): void
    {
        if ($reference->currency !== $price->currency || ! $reference->sameIntervalAs($price)) {
            throw BillingException::invalid('All items of a subscription must share one currency and billing interval.', 'items');
        }
    }

    private function assertCurrency(Customer $customer, string $currency): void
    {
        if ($customer->currency && $customer->currency !== $currency) {
            throw BillingException::invalid("Customer is billed in {$customer->currency}, not {$currency}.", 'items');
        }
    }

    private function assertNotEnded(Subscription $subscription): void
    {
        if ($subscription->status->isTerminal()) {
            throw BillingException::state("Subscription {$subscription->id} has ended.");
        }
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function trialEnd(array $options, CarbonImmutable $now): ?CarbonImmutable
    {
        $trialEnd = match (true) {
            isset($options['trial_end']) => CarbonImmutable::createFromTimestamp((int) $options['trial_end']),
            isset($options['trial_period_days']) => $now->addDays((int) $options['trial_period_days']),
            default => null,
        };

        if ($trialEnd && $trialEnd->lessThanOrEqualTo($now)) {
            throw BillingException::invalid('trial_end must be in the future.', 'trial_end');
        }

        return $trialEnd;
    }

    private function redeemableCoupon(string $id): Coupon
    {
        $coupon = Coupon::query()->find($id);

        if (! $coupon || ! $coupon->isRedeemable()) {
            throw BillingException::invalid("Coupon {$id} is not valid.", 'coupon');
        }

        return $coupon;
    }

    private function redeem(Coupon $coupon, Subscription $subscription): void
    {
        $coupon = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

        if (! $coupon->isRedeemable()) {
            throw BillingException::invalid("Coupon {$coupon->id} is not valid.", 'coupon');
        }

        $coupon->increment('times_redeemed');
        $start = CarbonImmutable::now();

        Discount::create([
            'coupon_id' => $coupon->id,
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'start' => $start,
            'end' => $coupon->duration === CouponDuration::Repeating ? $start->addMonthsNoOverflow($coupon->duration_in_months) : null,
        ]);
    }
}
