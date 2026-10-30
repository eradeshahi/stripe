<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingPortalSession;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Price;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a customer may do inside the portal. Every method is scoped to the session's customer and to the features
 * enabled in the session's configuration; the actual changes go through the same services as the API.
 */
class PortalService
{
    private const LIVE = [SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payments,
        private readonly CheckoutService $checkout,
    ) {}

    public function customer(BillingPortalSession $session): Customer
    {
        return Customer::query()->findOrFail($session->customer_id);
    }

    /** @return Collection<int, Subscription> */
    public function subscriptions(BillingPortalSession $session): Collection
    {
        return Subscription::query()
            ->where('customer_id', $session->customer_id)
            ->whereNotIn('status', [SubscriptionStatus::Canceled->value, SubscriptionStatus::IncompleteExpired->value])
            ->with('items.price.product')
            ->orderByDesc('id')
            ->get();
    }

    /** @return Collection<int, Invoice> */
    public function invoices(BillingPortalSession $session): Collection
    {
        return Invoice::query()
            ->where('customer_id', $session->customer_id)
            ->whereNot('status', InvoiceStatus::Draft->value)
            ->orderByDesc('id')
            ->limit(24)
            ->get();
    }

    public function subscription(BillingPortalSession $session, string $id): Subscription
    {
        return Subscription::query()->where('customer_id', $session->customer_id)->with('items.price.product')->find($id)
            ?? throw BillingException::missing('No such subscription.');
    }

    /** Pay-now on an open invoice: starts a provider payment and returns where to send the customer. */
    public function payUrl(BillingPortalSession $session, string $invoiceId, string $returnTo): string
    {
        $invoice = Invoice::query()->where('customer_id', $session->customer_id)->find($invoiceId) ?? throw BillingException::missing('No such invoice.');

        if (! $invoice->isOpen() || $invoice->amount_remaining <= 0) {
            throw BillingException::state('This invoice cannot be paid.');
        }

        if (! $this->checkout->providerConfigured()) {
            return $invoice->hostedUrl() ?? throw BillingException::state('This invoice cannot be paid online.');
        }

        /** @var Payment $payment */
        $payment = $this->payments->start($invoice, null, ['return_url' => $returnTo]);

        return $payment->redirect_url && preg_match('#^https?://#i', $payment->redirect_url)
            ? $payment->redirect_url
            : throw BillingException::state('The payment could not be started.');
    }

    public function canCancel(BillingPortalConfiguration $config, Subscription $subscription): bool
    {
        return $config->featureEnabled('subscription_cancel') && in_array($subscription->status, self::LIVE, true) && ! $subscription->scheduledCancelAt();
    }

    public function canReactivate(BillingPortalConfiguration $config, Subscription $subscription): bool
    {
        return $config->featureEnabled('subscription_cancel') && $subscription->cancel_at_period_end && ! $subscription->status->isTerminal();
    }

    public function cancel(BillingPortalConfiguration $config, Subscription $subscription, ?string $feedback, ?string $comment): Subscription
    {
        if (! $this->canCancel($config, $subscription)) {
            throw new BillingException('This subscription cannot be canceled from the portal.', errorCode: 'portal_feature_disabled');
        }

        $settings = $config->feature('subscription_cancel');
        $reasons = $settings['cancellation_reason'] ?? [];

        if ($feedback !== null && (! ($reasons['enabled'] ?? false) || ! in_array($feedback, $reasons['options'] ?? [], true))) {
            throw BillingException::invalid('That cancellation reason is not available.', 'feedback');
        }

        $details = array_filter(['feedback' => $feedback, 'comment' => $comment !== null ? mb_substr($comment, 0, 5000) : null]);

        if ($settings['mode'] === 'immediately') {
            $prorate = $settings['proration_behavior'] === 'create_prorations';

            return $this->subscriptions->cancel($subscription, invoiceNow: $prorate, prorate: $prorate, details: $details ?: null);
        }

        return $this->subscriptions->cancel($subscription, atPeriodEnd: true, details: $details ?: null);
    }

    public function reactivate(BillingPortalConfiguration $config, Subscription $subscription): Subscription
    {
        if (! $this->canReactivate($config, $subscription)) {
            throw new BillingException('This subscription cannot be renewed from the portal.', errorCode: 'portal_feature_disabled');
        }

        return $this->subscriptions->reactivate($subscription);
    }

    /**
     * Prices the customer may switch this subscription to, with the quantity bounds of their product.
     *
     * @return list<array{price: Price, minimum: int, maximum: int}>
     */
    public function switchOptions(BillingPortalConfiguration $config, Subscription $subscription): array
    {
        $update = $config->feature('subscription_update');
        $allowed = $update['default_allowed_updates'] ?? [];

        if (! ($update['enabled'] ?? false) || ! in_array($subscription->status, self::LIVE, true) || $subscription->items->count() !== 1
            || ! array_intersect($allowed, ['price', 'quantity'])) {
            return [];
        }

        $current = $subscription->items->first();
        $options = [];

        foreach ($update['products'] ?? [] as $entry) {
            $prices = Price::query()->with('product')->whereIn('id', $entry['prices'])->where('active', true)->where('currency', $subscription->currency)->get();

            foreach ($prices as $price) {
                if (! $price->product?->active || $price->isMetered() !== $current->price->isMetered()) {
                    continue;
                }

                if ($price->id === $current->price_id ? ! in_array('quantity', $allowed, true) : ! in_array('price', $allowed, true)) {
                    continue;
                }

                $quantity = $entry['adjustable_quantity'] ?? [];
                $adjustable = in_array('quantity', $allowed, true) && ($quantity['enabled'] ?? false) && ! $price->isMetered();
                $options[] = ['price' => $price, 'minimum' => $adjustable ? (int) $quantity['minimum'] : 1, 'maximum' => $adjustable ? (int) $quantity['maximum'] : 1, 'adjustable' => $adjustable];
            }
        }

        return $options;
    }

    public function switchPrice(BillingPortalConfiguration $config, Subscription $subscription, string $priceId, ?int $quantity): Subscription
    {
        $choice = collect($this->switchOptions($config, $subscription))->first(fn (array $o) => $o['price']->id === $priceId)
            ?? throw BillingException::invalid('That plan is not available for this subscription.', 'price');

        $item = $subscription->items->first();
        $newQuantity = $item->price->isMetered() ? null : ($choice['adjustable'] ? ($quantity ?? $item->quantity) : $item->quantity);

        if ($newQuantity !== null && $choice['adjustable'] && ($newQuantity < $choice['minimum'] || $newQuantity > $choice['maximum'])) {
            throw BillingException::invalid('That quantity is not allowed.', 'quantity');
        }

        if ($choice['price']->id === $item->price_id && $newQuantity === $item->quantity) {
            throw BillingException::invalid('Nothing to change.', 'price');
        }

        $settings = $config->feature('subscription_update');

        if ($subscription->schedule_id) {
            throw new BillingException('This subscription has scheduled changes; please contact the merchant.', errorCode: 'subscription_managed_by_schedule');
        }

        if ($this->mustWaitForPeriodEnd($settings, $item->price, $item->quantity, $choice['price'], $newQuantity)) {
            return $this->scheduleAtPeriodEnd($subscription, $choice['price'], $newQuantity);
        }

        $line = ['id' => $item->id, 'price' => $choice['price']->id] + ($newQuantity !== null ? ['quantity' => $newQuantity] : []);

        return $this->subscriptions->update($subscription, [
            'items' => [$line],
            'proration_behavior' => $settings['proration_behavior'] ?? 'create_prorations',
            'billing_cycle_anchor' => $settings['billing_cycle_anchor'] ?? 'unchanged',
        ]);
    }

    /** Wraps the subscription in a two-phase schedule: unchanged until the period ends, then the new price. */
    private function scheduleAtPeriodEnd(Subscription $subscription, Price $to, ?int $quantity): Subscription
    {
        $manager = app(ScheduleManager::class);

        return DB::transaction(function () use ($manager, $subscription, $to, $quantity): Subscription {
            $schedule = $manager->fromSubscription($subscription);
            $current = $schedule->phases()->orderBy('position')->firstOrFail();

            $manager->update($schedule, [
                'end_behavior' => 'release',
                'proration_behavior' => 'none',
                'phases' => [
                    [
                        'start_date' => $current->start_date->getTimestamp(),
                        'end_date' => $current->end_date->getTimestamp(),
                        'items' => $current->items,
                        'discounts' => $current->discounts ?? [],
                    ],
                    [
                        'items' => [['price' => $to->id] + ($quantity !== null ? ['quantity' => $quantity] : [])],
                        'discounts' => $current->discounts ?? [],
                        'iterations' => 1,
                        'proration_behavior' => 'none',
                    ],
                ],
            ]);

            return $subscription->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function mustWaitForPeriodEnd(array $settings, Price $from, ?int $fromQuantity, Price $to, ?int $toQuantity): bool
    {
        foreach ($settings['schedule_at_period_end']['conditions'] ?? [] as $condition) {
            $matches = match ($condition['type']) {
                'decreasing_item_amount' => $to->amountForQuantity($toQuantity ?? 1) < $from->amountForQuantity($fromQuantity ?? 1),
                'shortening_interval' => $this->days($to->recurring_interval, $to->recurring_interval_count) < $this->days($from->recurring_interval, $from->recurring_interval_count),
                default => false,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private function days(RecurringInterval $interval, int $count): int
    {
        return $count * match ($interval) {
            RecurringInterval::Day => 1,
            RecurringInterval::Week => 7,
            RecurringInterval::Month => 30,
            RecurringInterval::Year => 365,
        };
    }
}
