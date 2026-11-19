<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\RecurringInterval;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Support\Clock;
use App\Http\Rules\CountryCode;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingPortalSession;
use App\Models\Customer;
use App\Models\CustomerTaxId;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Price;
use App\Models\PromotionCode;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * What a customer may do inside the portal. Every method is scoped to the session's customer and to the features
 * enabled in the session's configuration; the actual changes go through the same services as the API.
 */
class PortalService
{
    public const CUSTOMER_FIELDS = ['address', 'email', 'name', 'phone', 'shipping', 'tax_id'];

    private const LIVE = [SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PaymentService $payments,
        private readonly CheckoutService $checkout,
        private readonly CustomerService $customers,
        private readonly EventRecorder $events,
        private readonly AuditLogger $audit,
        private readonly PaymentMethodService $paymentMethods,
        private readonly GatewayResolver $gateways,
        private readonly SetupSessionService $setups,
    ) {}

    public function customer(BillingPortalSession $session): Customer
    {
        return Customer::query()->findOrFail($session->customer_id);
    }

    /**
     * Display only: the portal never shows tokens, just what identifies the method to the customer.
     *
     * @return Collection<int, PaymentMethod>
     */
    public function paymentMethods(BillingPortalSession $session): Collection
    {
        return PaymentMethod::query()->where('customer_id', $session->customer_id)->orderBy('id')->get();
    }

    public function canSetDefaultPaymentMethod(BillingPortalConfiguration $config): bool
    {
        return $config->featureEnabled('payment_method_update');
    }

    /** Makes the method the customer's default and the one their subscriptions with a default of their own use. */
    public function setDefaultPaymentMethod(BillingPortalSession $session, BillingPortalConfiguration $config, string $id): PaymentMethod
    {
        if (! $this->canSetDefaultPaymentMethod($config)) {
            throw new BillingException('Payment method changes are not enabled.', status: 403, errorCode: 'portal_feature_disabled');
        }

        $method = PaymentMethod::query()->where('customer_id', $session->customer_id)->find($id)
            ?? throw BillingException::missing('No such payment method.');

        $this->paymentMethods->setDefault($this->customer($session), $method, propagate: true);

        return $method;
    }

    /** "Add a card": with payment method changes enabled and a connection that can open a setup session for the customer. */
    public function canAddPaymentMethod(BillingPortalSession $session, BillingPortalConfiguration $config): bool
    {
        return $this->canSetDefaultPaymentMethod($config) && $this->setups->available($this->customer($session));
    }

    /** Opens a mode=setup checkout session at the gateway and returns its page; the customer comes back to the portal. */
    public function addPaymentMethodUrl(BillingPortalSession $session, BillingPortalConfiguration $config, string $returnTo): string
    {
        if (! $this->canSetDefaultPaymentMethod($config)) {
            throw new BillingException('Payment method changes are not enabled.', status: 403, errorCode: 'portal_feature_disabled');
        }

        return $this->setups->start($this->customer($session), $returnTo, $returnTo)->url()
            ?? throw BillingException::state('The page to add a payment method could not be opened.');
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

    /**
     * The history links straight to hosted invoice pages, so links that are about to lapse are renewed (on the
     * customer's clock time, which is what the hosted page checks).
     *
     * @return Collection<int, Invoice>
     */
    public function invoices(BillingPortalSession $session): Collection
    {
        $invoices = Invoice::query()
            ->where('customer_id', $session->customer_id)
            ->whereNot('status', InvoiceStatus::Draft->value)
            ->orderByDesc('id')
            ->limit(24)
            ->get();

        $now = now()->toImmutable();
        $stale = $invoices->filter(fn (Invoice $i) => $i->hosted_token && $i->hostedLinkExpiresAt()->lt($now->addDay()))->modelKeys();

        if ($stale !== []) {
            Invoice::query()->whereKey($stale)->update(['hosted_link_renewed_at' => $now]);
        }

        return $invoices;
    }

    public function subscription(BillingPortalSession $session, string $id): Subscription
    {
        return Subscription::query()->where('customer_id', $session->customer_id)->with('items.price.product')->find($id)
            ?? throw BillingException::missing('No such subscription.');
    }

    /** Whether the portal offers "Pay now" for this invoice; without a gateway it shows the merchant-payment note. */
    public function canPayOnline(Invoice $invoice): bool
    {
        return $invoice->isOpen() && $invoice->amount_remaining > 0 && $this->gateways->canCollect($invoice->currency, $invoice->amount_remaining);
    }

    /** Pay-now on an open invoice: starts a gateway payment and returns where to send the customer. */
    public function payUrl(BillingPortalSession $session, string $invoiceId, string $returnTo): string
    {
        $invoice = Invoice::query()->where('customer_id', $session->customer_id)->find($invoiceId) ?? throw BillingException::missing('No such invoice.');

        if (! $invoice->isOpen() || $invoice->amount_remaining <= 0) {
            throw BillingException::state('This invoice cannot be paid.');
        }

        // No gateway (the hosted page shows how to pay the merchant) or several (the customer picks one there).
        if (count($this->gateways->choices($invoice->currency, $invoice->amount_remaining)) !== 1) {
            $invoice->hosted_token && $invoice->update(['hosted_link_renewed_at' => now()]);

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
            $prices = Price::query()->with('product')->whereIn('id', $entry['prices'])->where('active', true)->get()
                ->filter(fn (Price $price) => $price->supportsCurrency($subscription->currency));

            foreach ($prices as $price) {
                if (! $price->product?->active || $price->isMetered() !== $current->price->isMetered()) {
                    continue;
                }

                if ($price->id === $current->price_id ? ! in_array('quantity', $allowed, true) : ! in_array('price', $allowed, true)) {
                    continue;
                }

                $quantity = $entry['adjustable_quantity'] ?? [];
                $adjustable = in_array('quantity', $allowed, true) && ($quantity['enabled'] ?? false) && ! $price->isMetered();
                // The copy carries the amounts of the subscription's currency (same id), so the pages show what will be billed.
                $options[] = ['price' => $price->billedIn($subscription->currency), 'minimum' => $adjustable ? (int) $quantity['minimum'] : 1, 'maximum' => $adjustable ? (int) $quantity['maximum'] : 1, 'adjustable' => $adjustable];
            }
        }

        return $options;
    }

    /**
     * Resolves a requested price/quantity against the configuration without applying it.
     *
     * @return array{choice: array<string, mixed>, item: SubscriptionItem, quantity: ?int}
     */
    public function planChange(BillingPortalConfiguration $config, Subscription $subscription, string $priceId, ?int $quantity): array
    {
        $choice = collect($this->switchOptions($config, $subscription))->first(fn (array $o) => $o['price']->id === $priceId)
            ?? throw BillingException::invalid('That plan is not available for this subscription.', 'price');

        $item = $subscription->items->first();
        $newQuantity = $item->price->isMetered() ? null : ($choice['adjustable'] ? ($quantity ?? $item->quantity) : $item->quantity);

        if ($newQuantity !== null && $choice['adjustable'] && ($newQuantity < $choice['minimum'] || $newQuantity > $choice['maximum'])) {
            throw BillingException::invalid('That quantity is not allowed.', 'quantity');
        }

        return ['choice' => $choice, 'item' => $item, 'quantity' => $newQuantity];
    }

    public function switchPrice(BillingPortalConfiguration $config, Subscription $subscription, string $priceId, ?int $quantity): Subscription
    {
        ['choice' => $choice, 'item' => $item, 'quantity' => $newQuantity] = $this->planChange($config, $subscription, $priceId, $quantity);

        if ($choice['price']->id === $item->price_id && $newQuantity === $item->quantity) {
            throw BillingException::invalid('Nothing to change.', 'price');
        }

        $settings = $config->feature('subscription_update');

        if ($subscription->schedule_id) {
            throw new BillingException('This subscription has scheduled changes; please contact the merchant.', errorCode: 'subscription_managed_by_schedule');
        }

        if ($this->mustWaitForPeriodEnd($settings, $item->price->billedIn($subscription->currency), $item->quantity, $choice['price'], $newQuantity)) {
            return $this->scheduleAtPeriodEnd($subscription, $choice['price'], $newQuantity);
        }

        $line = ['id' => $item->id, 'price' => $choice['price']->id] + ($newQuantity !== null ? ['quantity' => $newQuantity] : []);
        $trialing = $subscription->status === SubscriptionStatus::Trialing;
        $timing = match (true) {
            $trialing && ($settings['trial_update_behavior'] ?? 'end_trial') === 'end_trial' => ['trial_end' => 'now'],
            $trialing => ['billing_cycle_anchor' => 'unchanged'],
            default => ['billing_cycle_anchor' => $settings['billing_cycle_anchor'] ?? 'unchanged'],
        };

        return $this->subscriptions->update($subscription, [
            'items' => [$line],
            'proration_behavior' => $settings['proration_behavior'] ?? 'create_prorations',
        ] + $timing);
    }

    public function canApplyPromotion(BillingPortalConfiguration $config, Subscription $subscription): bool
    {
        $update = $config->feature('subscription_update');

        return ($update['enabled'] ?? false) && in_array('promotion_code', $update['default_allowed_updates'] ?? [], true)
            && in_array($subscription->status, self::LIVE, true) && ! $subscription->schedule_id;
    }

    /** Every miss gets the same message so codes cannot be probed. */
    public function applyPromotionCode(BillingPortalConfiguration $config, Subscription $subscription, string $input): Subscription
    {
        if (! $this->canApplyPromotion($config, $subscription)) {
            throw new BillingException('Promotion codes cannot be applied to this subscription.', status: 403, errorCode: 'portal_feature_disabled');
        }

        $code = trim($input);
        $invalid = new BillingException('This promotion code is not valid.', param: 'promotion_code', errorCode: 'promotion_code_invalid');

        if (! preg_match('/^[A-Za-z0-9-]{1,500}$/', $code)) {
            throw $invalid;
        }

        $promotion = PromotionCode::query()->with('coupon')
            ->where('code_normalized', strtolower($code))
            ->where('active_flag', true)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $subscription->customer_id))
            ->get()
            ->sortBy(fn (PromotionCode $p) => $p->customer_id === null ? 1 : 0)
            ->first(fn (PromotionCode $p) => $p->isUsable())
            ?? throw $invalid;

        if ($subscription->discounts()->subscriptionLevel()->where('promotion_code_id', $promotion->id)->exists()) {
            throw BillingException::state('This promotion code is already applied.');
        }

        return $this->subscriptions->update($subscription, ['promotion_code' => $promotion->id, 'proration_behavior' => 'none']);
    }

    /** Applies the change stored on a subscription_update_confirm session, once. */
    public function confirmUpdate(BillingPortalSession $session, BillingPortalConfiguration $config): Subscription
    {
        return DB::transaction(function () use ($session, $config): Subscription {
            $locked = BillingPortalSession::query()->lockForUpdate()->findOrFail($session->id);
            $flow = $locked->flow ?? [];

            if (($flow['type'] ?? null) !== 'subscription_update_confirm') {
                throw BillingException::invalid('This session has no update to confirm.');
            }

            if (! empty($flow['completed_at'])) {
                throw BillingException::state('This change was already applied.');
            }

            $payload = $flow['subscription_update_confirm'];
            $entry = $payload['items'][0];

            if ($payload['discounts'] ?? []) {
                $this->subscriptions->update($this->subscription($locked, $payload['subscription']), ['discounts' => $payload['discounts'], 'proration_behavior' => 'none']);
            }

            $subscription = $this->subscription($locked, $payload['subscription']);
            $item = $subscription->items->firstWhere('id', $entry['id']) ?? throw BillingException::state('The subscription changed; please start again from the merchant.');
            $price = $entry['price'] ?? $item->price_id;
            $quantity = $entry['quantity'] ?? null;

            if ($price !== $item->price_id || ($quantity !== null && $quantity !== $item->quantity)) {
                $subscription = $this->switchPrice($config, $subscription, $price, $quantity);
            }

            $locked->flow = $flow + ['completed_at' => now()->getTimestamp()];
            $locked->save();

            return $subscription;
        });
    }

    /** @return list<string> fields the customer may edit; empty when the feature is off */
    public function customerFields(BillingPortalConfiguration $config): array
    {
        if (! $config->featureEnabled('customer_update')) {
            return [];
        }

        return array_values(array_intersect(self::CUSTOMER_FIELDS, $config->feature('customer_update')['allowed_updates'] ?? []));
    }

    /**
     * Only fields listed in the configuration are validated and written; everything else in the request is dropped.
     *
     * @param  array<string, mixed>  $input
     */
    public function updateCustomer(BillingPortalSession $session, BillingPortalConfiguration $config, array $input, ?string $ip = null): Customer
    {
        $fields = $this->customerFields($config);

        if ($fields === []) {
            throw new BillingException('Profile changes are not enabled.', status: 403, errorCode: 'portal_feature_disabled');
        }

        $address = fn (string $prefix) => [
            "{$prefix}.line1" => ['nullable', 'string', 'max:200'],
            "{$prefix}.line2" => ['nullable', 'string', 'max:200'],
            "{$prefix}.city" => ['nullable', 'string', 'max:100'],
            "{$prefix}.state" => ['nullable', 'string', 'max:100'],
            "{$prefix}.postal_code" => ['nullable', 'string', 'max:30'],
            "{$prefix}.country" => ['nullable', 'string', new CountryCode],
        ];

        $rules = [
            'name' => ['nullable', 'string', 'max:256', 'not_regex:/\p{C}/u'],
            'email' => ['sometimes', 'required', 'string', 'max:512', 'regex:/^[^@\s]+@[^@\s]+$/'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'array'],
            ...$address('address'),
            'shipping' => ['nullable', 'array'],
            'shipping.name' => ['nullable', 'string', 'max:256', 'not_regex:/\p{C}/u'],
            'shipping.phone' => ['nullable', 'string', 'max:20'],
            ...$address('shipping.address'),
            'tax_id' => ['nullable', 'array'],
            'tax_id.type' => ['required_with:tax_id.value', 'nullable', 'string', 'regex:/^[a-z_]{2,40}$/'],
            'tax_id.value' => ['required_with:tax_id.type', 'nullable', 'string', 'max:255'],
            'remove_tax_ids' => ['nullable', 'array', 'max:5'],
            'remove_tax_ids.*' => ['string', 'max:64'],
        ];

        $rules = array_filter($rules, function (string $key) use ($fields): bool {
            $root = explode('.', $key)[0];

            return in_array($root === 'remove_tax_ids' ? 'tax_id' : $root, $fields, true);
        }, ARRAY_FILTER_USE_KEY);

        $data = Validator::validate($input, $rules);
        $customer = $this->customer($session);
        $changes = array_intersect_key($data, array_flip(['name', 'email', 'phone', 'address', 'shipping']));
        $before = $customer->only(array_keys($changes));

        return DB::transaction(function () use ($customer, $changes, $data, $before, $session, $ip): Customer {
            $this->customers->update($customer, $changes);
            $this->syncTaxIds($customer, $data);

            $after = $customer->only(array_keys($changes));

            if ($before !== $after) {
                $this->audit->recordPortal($session->customer_id, 'customer.updated', $customer, $before, $after, $ip);
            }

            return $customer;
        });
    }

    /** @param  array<string, mixed>  $data */
    private function syncTaxIds(Customer $customer, array $data): void
    {
        foreach ($customer->taxIds()->whereIn('id', $data['remove_tax_ids'] ?? [])->get() as $taxId) {
            $taxId->delete();
            $this->events->record('customer.tax_id.deleted', $taxId);
        }

        $new = $data['tax_id'] ?? null;

        if (! $new || empty($new['type']) || empty($new['value'])) {
            return;
        }

        if ($customer->taxIds()->count() >= CustomerTaxId::MAX_PER_CUSTOMER) {
            throw BillingException::invalid('A customer can have at most :max tax IDs.', 'tax_id', replace: ['max' => CustomerTaxId::MAX_PER_CUSTOMER]);
        }

        $taxId = $customer->taxIds()->create($new + ['country' => CustomerTaxId::countryFor($new['type'])]);
        $this->events->record('customer.tax_id.created', $taxId);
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
