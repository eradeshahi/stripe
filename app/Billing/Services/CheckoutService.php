<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Payments\Gateways\GatewayTarget;
use App\Billing\Support\Amount;
use App\Billing\Support\BillingContext;
use App\Billing\Support\CheckoutCollection;
use App\Billing\Support\Countries;
use App\Billing\Support\CustomText;
use App\Billing\Support\Period;
use App\Billing\Support\RedirectUrlGuard;
use App\Http\Rules\CountryCode;
use App\Http\Rules\Metadata;
use App\Models\Account;
use App\Models\CheckoutSession;
use App\Models\CheckoutSessionItem;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\PromotionCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Checkout Sessions (mode=subscription). The hosted page is the only place a session is completed; completion creates
 * the customer and subscription (payment_behavior=default_incomplete) and the first payment is then started through
 * PaymentService, so no money is ever handled here.
 */
class CheckoutService
{
    private const MAX_ITEMS_PER_KIND = 20;

    private const MIN_TTL_MINUTES = 30;

    private const MAX_TTL_HOURS = 24;

    private const FIELDS = [
        'mode', 'ui_mode', 'line_items', 'success_url', 'cancel_url', 'customer', 'customer_email', 'client_reference_id',
        'allow_promotion_codes', 'discounts', 'subscription_data', 'payment_method_collection', 'billing_address_collection',
        'expires_at', 'locale', 'metadata', 'submit_type', 'currency', 'automatic_tax', 'customer_creation',
        'custom_text', 'phone_number_collection', 'shipping_address_collection', 'consent_collection',
    ];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly CustomerService $customers,
        private readonly DiscountService $discounts,
        private readonly PaymentService $payments,
        private readonly EventRecorder $events,
        private readonly RedirectUrlGuard $redirects,
        private readonly BillingContext $context,
        private readonly ProrationService $prorations,
        private readonly InvoiceService $invoices,
        private readonly InvoiceItemService $invoiceItems,
        private readonly GatewayResolver $gateways,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  bool  $linkVisit  a payment link opens it: the link's settings were checked when it was saved
     */
    public function create(array $input, bool $linkVisit = false): CheckoutSession
    {
        $input = CheckoutCollection::prepare($this->booleans($input));
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        if (array_key_exists('custom_text', $input)) {
            $input['custom_text'] = CustomText::prepare($input['custom_text']);
        }

        $data = Validator::validate($input, [
            'mode' => ['required', 'string'],
            'ui_mode' => ['nullable', Rule::in(['hosted_page', 'hosted'])],
            'line_items' => ['required', 'array', 'min:1', 'max:'.(self::MAX_ITEMS_PER_KIND * 2)],
            'line_items.*' => ['array'],
            'line_items.*.price' => ['required', 'string'],
            'line_items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'line_items.*.tax_rates' => ['nullable', 'array', 'max:5'],
            'line_items.*.tax_rates.*' => ['string'],
            'line_items.*.adjustable_quantity' => ['nullable', 'array'],
            'line_items.*.adjustable_quantity.enabled' => ['required_with:line_items.*.adjustable_quantity', 'boolean'],
            'line_items.*.adjustable_quantity.minimum' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'line_items.*.adjustable_quantity.maximum' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'success_url' => ['required', 'string'],
            'cancel_url' => ['nullable', 'string'],
            'customer' => ['nullable', 'string'],
            'customer_email' => ['nullable', 'email', 'max:800'],
            'client_reference_id' => ['nullable', 'string', 'max:200'],
            'allow_promotion_codes' => ['nullable', 'boolean'],
            'discounts' => ['nullable', 'array', 'max:1'],
            'discounts.*.coupon' => ['nullable', 'string'],
            'discounts.*.promotion_code' => ['nullable', 'string'],
            'subscription_data' => ['nullable', 'array'],
            'subscription_data.trial_period_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'subscription_data.trial_end' => ['nullable', 'integer'],
            'subscription_data.trial_settings.end_behavior.missing_payment_method' => ['nullable', Rule::in(['cancel', 'create_invoice', 'pause'])],
            'subscription_data.metadata' => ['nullable', new Metadata],
            'subscription_data.description' => ['nullable', 'string', 'max:500'],
            'subscription_data.billing_cycle_anchor' => ['nullable', 'integer'],
            'subscription_data.proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none'])],
            'payment_method_collection' => ['nullable', Rule::in(['always', 'if_required'])],
            'billing_address_collection' => ['nullable', Rule::in(['auto', 'required'])],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'customer_creation' => ['nullable', Rule::in(['always', 'if_required'])],
            'automatic_tax' => ['nullable', 'array'],
            'automatic_tax.enabled' => ['required_with:automatic_tax', 'boolean'],
            'phone_number_collection' => ['nullable', 'array'],
            'phone_number_collection.enabled' => ['required_with:phone_number_collection', 'boolean'],
            ...CustomText::rules(),
            ...CheckoutCollection::rules(),
            'expires_at' => ['nullable', 'integer'],
            'locale' => ['nullable', 'string', 'max:20'],
            'metadata' => ['nullable', new Metadata],
        ]);

        if (! in_array($data['mode'], ['subscription', 'payment'], true)) {
            throw new BillingException("mode ':mode' is not supported; only subscription, payment and setup sessions can be created.", param: 'mode', errorCode: 'parameter_unsupported', replace: ['mode' => $data['mode']]);
        }

        $this->assertModeParameters($data);

        $success = $this->redirects->assert($data['success_url'], 'success_url');
        $cancel = $this->redirects->assert($data['cancel_url'] ?? null, 'cancel_url');
        $customer = $this->findCustomer($data['customer'] ?? null);
        $subscriptionData = $this->subscriptionData($data['subscription_data'] ?? []);
        $discountEntries = $this->validatedDiscounts($data);
        [$items, $currency] = $this->resolveItems($data['line_items'], $data['mode'], isset($data['currency']) ? strtolower($data['currency']) : null, $customer);
        $expiresAt = $this->expiry($data['expires_at'] ?? null);
        $automaticTax = (bool) ($data['automatic_tax']['enabled'] ?? false);
        // Tax needs a location: the page asks for the address unless the customer already has one.
        $needsLocation = $automaticTax && app(AutomaticTaxService::class)->status($customer) === AutomaticTaxService::REQUIRES_LOCATION;
        $billingAddress = $needsLocation ? 'required' : ($data['billing_address_collection'] ?? 'auto');

        if ($automaticTax && array_filter(array_column($items, 'tax_rates'))) {
            throw BillingException::invalid('tax_rates cannot be combined with automatic_tax.', 'line_items');
        }

        $customText = CustomText::merge(null, $data['custom_text'] ?? []);
        $countries = CheckoutCollection::countries($data['shipping_address_collection'] ?? null);
        $terms = CheckoutCollection::terms($data['consent_collection'] ?? null);
        CheckoutCollection::assertConsistent($customText, $countries, $terms, ! $linkVisit);

        [$token, $hash] = CheckoutSession::newSecret();
        $due = $this->dueToday($items, $subscriptionData);
        $itemDiscounts = $this->estimateDiscounts($items, $discountEntries, $due, $currency);
        $tax = $this->estimateTax($items, $due, $itemDiscounts, $customer, $currency, $automaticTax);

        // Something to pay right away needs a gateway; a session with nothing due now (a trial) does not.
        if (Amount::sum($due) - array_sum($itemDiscounts) > 0 && ! $this->gateways->canCollect($currency)) {
            throw GatewayException::unavailable('No payment gateway can collect '.strtoupper($currency).' payments, so this session could not be paid. Connect a payment gateway, or bill the customer with an invoice and report the payment.');
        }

        return DB::transaction(function () use ($data, $success, $cancel, $customer, $subscriptionData, $discountEntries, $items, $expiresAt, $currency, $token, $hash, $due, $itemDiscounts, $automaticTax, $billingAddress, $tax, $customText, $countries, $terms): CheckoutSession {
            $subtotal = $tax['subtotal'] ?? Amount::sum($due);
            $discount = array_sum($itemDiscounts);

            $session = CheckoutSession::create([
                'mode' => $data['mode'],
                'customer_creation' => $data['mode'] === 'payment' ? ($data['customer_creation'] ?? 'if_required') : null,
                'secret' => $token,
                'secret_hash' => $hash,
                'success_url' => $success,
                'cancel_url' => $cancel,
                'client_reference' => $data['client_reference_id'] ?? null,
                'customer_id' => $customer?->id,
                'customer_email' => $customer ? null : ($data['customer_email'] ?? null),
                'currency' => $currency,
                'amount_subtotal' => $subtotal,
                'amount_discount' => $discount,
                'amount_tax' => $tax['tax'] ?? 0,
                'amount_total' => $tax['total'] ?? $subtotal - $discount,
                'discounts' => $discountEntries ?: null,
                'allow_promotion_codes' => (bool) ($data['allow_promotion_codes'] ?? false),
                'payment_method_collection' => $data['payment_method_collection'] ?? 'always',
                'billing_address_collection' => $billingAddress,
                'automatic_tax_enabled' => $automaticTax,
                'phone_number_collection' => (bool) ($data['phone_number_collection']['enabled'] ?? false),
                'custom_text' => $customText,
                'shipping_allowed_countries' => $countries,
                'consent_terms_of_service' => $terms,
                'subscription_data' => $subscriptionData ?: null,
                'locale' => $data['locale'] ?? null,
                'metadata' => Metadata::normalize($data['metadata'] ?? null) ?: null,
                'expires_at' => $expiresAt,
                'ui_mode' => $data['ui_mode'] ?? 'hosted_page',
            ]);

            foreach ($items as $index => $item) {
                CheckoutSessionItem::create([
                    'checkout_session_id' => $session->id,
                    'price_id' => $item['price']->id,
                    'description' => $item['price']->product->name,
                    'quantity' => $item['quantity'],
                    'adjustable_quantity' => $item['adjustable'],
                    'unit_amount' => $item['price']->billedIn($currency)->unit_amount,
                    'amount_subtotal' => $item['amount'],
                    'amount_discount' => $itemDiscounts[$index],
                    'amount_tax' => $tax['items'][$index]['tax'] ?? 0,
                    'amount_total' => $item['amount'] - $itemDiscounts[$index] + ($tax['items'][$index]['exclusive'] ?? 0),
                    'currency' => $currency,
                    'recurring' => $item['price']->isRecurring(),
                    'tax_rates' => $item['tax_rates'] ?: null,
                ]);
            }

            return $session->refresh()->load('items');
        });
    }

    /**
     * The tax an open session shows before payment, from the same rules and invoice math as the first invoice: automatic
     * tax, or the items' tax_rates and the customer's default_tax_rates. Null when there is nothing to estimate, or while
     * automatic tax has no location yet (the final tax is computed at completion either way).
     *
     * @param  list<array{price: Price, amount: int, tax_rates: list<string>}>  $items
     * @param  list<int>  $due
     * @param  list<int>  $itemDiscounts
     * @return array{subtotal: int, total: int, tax: int, items: list<array{tax: int, exclusive: int}>}|null
     */
    private function estimateTax(array $items, array $due, array $itemDiscounts, ?Customer $customer, string $currency, bool $automaticTax): ?array
    {
        $lines = array_map(fn (array $item, int $i) => [
            'amount' => $due[$i] - $itemDiscounts[$i], 'price_id' => $item['price']->id, 'product_id' => $item['price']->product_id,
            'tax_rate_ids' => $item['tax_rates'] ?: null,
        ], $items, array_keys($items));
        $defaults = [];

        if ($automaticTax) {
            $automatic = app(AutomaticTaxService::class);

            if ($automatic->status($customer) === AutomaticTaxService::REQUIRES_LOCATION) {
                return null;
            }

            ['lines' => $lines] = $automatic->apply($lines, $customer, $currency);
        } else {
            $defaults = $this->invoices->defaultTaxRates(null, $customer);

            if ($defaults === [] && ! array_filter(array_column($items, 'tax_rates'))) {
                return null;
            }
        }

        $result = app(InvoiceCalculator::class)->compute($lines, [], $currency, $defaults, $this->invoices->isTaxExempt($customer));

        return [
            'subtotal' => Amount::sum($due) - array_sum(array_column($result['lines'], 'exempt_amount')),
            'total' => $result['total'],
            'tax' => (int) array_sum(array_column($result['taxes'], 'amount')),
            'items' => array_map(fn (array $line) => ['tax' => (int) array_sum(array_column($line['taxes'], 'amount')), 'exclusive' => $line['tax_amount']], $result['lines']),
        ];
    }

    /**
     * Applies the line item rules of create() without creating anything (payment links).
     *
     * @param  list<array<string, mixed>>  $lineItems
     */
    public function validateLineItems(array $lineItems, string $mode = 'subscription', ?string $currency = null): void
    {
        $this->resolveItems($lineItems, $mode, $currency, null);
    }

    /**
     * One-time prices only make a payment session; a recurring one makes it a subscription session.
     *
     * @param  list<array<string, mixed>>  $lineItems
     */
    public function modeFor(array $lineItems): string
    {
        $recurring = Price::query()->whereIn('id', array_column($lineItems, 'price'))->where('type', 'recurring')->exists();

        return $recurring ? 'subscription' : 'payment';
    }

    public function refresh(CheckoutSession $session): CheckoutSession
    {
        return $session->hasLapsed() ? $this->expire($session, lapsedOnly: true) : $session;
    }

    public function expire(CheckoutSession $session, bool $lapsedOnly = false): CheckoutSession
    {
        // The gateway's own setup page would otherwise keep saving cards to the customer until its expires_at.
        if (! $lapsedOnly && $session->mode === 'setup' && $session->isOpen() && $session->provider_reference !== null) {
            $this->expireAtGateway($session);
        }

        return DB::transaction(function () use ($session, $lapsedOnly): CheckoutSession {
            $session = CheckoutSession::query()->lockForUpdate()->findOrFail($session->id);

            if ($lapsedOnly && (! $session->isOpen() || ! $session->hasLapsed())) {
                return $session;
            }

            if (! $session->isOpen()) {
                throw new BillingException('Only open Checkout Sessions can be expired.', errorCode: 'checkout_session_not_open');
            }

            $session->update(['status' => 'expired']);
            $this->events->record('checkout.session.expired', $session);

            return $session;
        });
    }

    private function expireAtGateway(CheckoutSession $session): void
    {
        $gateway = PaymentGateway::query()->find($session->payment_gateway_id);

        if ($gateway?->definition() === null) {
            return;
        }

        try {
            app(GatewayRegistry::class)->make($gateway->connection())->expireSetup($session);
        } catch (HttpClientException|RuntimeException $e) {
            if ($e instanceof BillingException) {
                throw $e;
            }

            throw BillingException::state('The session could not be expired at the payment gateway; try again.');
        }
    }

    /** Sweep: run inside a billing context. Sessions of test clock customers lapse on their clock's time when next read. */
    public function expireDue(): int
    {
        $due = CheckoutSession::query()->where('status', 'open')->where('expires_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhereNotIn('customer_id', fn ($c) => $c->select('id')->from('customers')->whereNotNull('test_clock_id')))
            ->pluck('id');

        foreach ($due as $id) {
            try {
                $this->expire(CheckoutSession::query()->findOrFail($id), lapsedOnly: true);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $due->count();
    }

    /** Sweeps every account and mode; used by the scheduled command. */
    public function expireDueEverywhere(): int
    {
        $total = 0;

        Account::query()->each(function (Account $account) use (&$total): void {
            foreach ([false, true] as $livemode) {
                try {
                    $total += $this->context->runAs($account, $livemode, fn () => $this->expireDue());
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });

        return $total;
    }

    /**
     * Customer submitted the hosted page: creates the customer and subscription and marks the session complete.
     * Starting the payment is a separate step (startPayment) because it must run outside this transaction.
     *
     * @param  array<string, mixed>  $input  email, name, address[], promotion_code, quantities[<item id>]
     */
    public function complete(CheckoutSession $session, array $input = []): CheckoutSession
    {
        $session = $this->refresh($session);

        if (! $session->isOpen()) {
            throw new BillingException($session->status === 'expired' ? 'This checkout session has expired.' : 'This checkout session is no longer open.', status: 410, errorCode: 'checkout_session_closed');
        }

        return DB::transaction(function () use ($session, $input): CheckoutSession {
            $session = CheckoutSession::query()->lockForUpdate()->findOrFail($session->id);

            if (! $session->isOpen()) {
                throw BillingException::state('This checkout session is no longer open.');
            }

            $session->load('items');
            $payment = $session->mode === 'payment';
            $phone = $this->phone($session, $input);
            $shipping = $this->shipping($session, $input);
            $consent = $this->consent($session, $input);
            $link = $this->lockLink($session);
            $customer = $this->resolveCustomer($session, $input, $phone, $shipping);
            [$items, $oneTime] = $this->subscriptionLines($session, (array) ($input['quantities'] ?? []));

            if ($payment) {
                $subscription = null;
                $invoice = $this->oneTimeInvoice($session, $input, $customer, $oneTime);
            } else {
                $subscription = $this->subscriptions->create($customer, $items, $this->subscriptionOptions($session, $input, $customer, $oneTime));
                $invoice = $subscription->latest_invoice_id ? Invoice::query()->find($subscription->latest_invoice_id) : null;
            }

            $settled = ! $invoice || $invoice->status === InvoiceStatus::Paid || $invoice->amount_due <= 0;

            $session->update([
                'status' => 'complete',
                'payment_status' => match (true) {
                    ! $settled => 'unpaid',
                    $payment => $invoice->total > 0 ? 'paid' : 'no_payment_required',
                    $subscription->status === SubscriptionStatus::Trialing || $session->payment_method_collection === 'always' => 'paid',
                    default => 'no_payment_required',
                },
                'customer_id' => $customer->guest ? null : $customer->id,
                'customer_details' => [
                    'email' => $customer->email,
                    'name' => $customer->name,
                    'address' => $customer->address,
                    'phone' => $phone,
                    'tax_exempt' => $customer->tax_exempt ?? 'none',
                    'tax_ids' => [],
                ],
                'shipping_details' => $shipping,
                'consent' => $consent,
                'subscription_id' => $subscription?->id,
                'invoice_id' => $invoice?->id,
                'amount_subtotal' => $invoice?->subtotal ?? $session->amount_subtotal,
                'amount_total' => $invoice?->total ?? 0,
                'amount_discount' => $invoice?->total_discount_amount ?? 0,
                'amount_tax' => $invoice ? (int) array_sum(array_column($invoice->total_taxes ?? [], 'amount')) : 0,
                'automatic_tax_status' => $invoice?->automatic_tax_status,
                'completed_at' => now(),
            ]);

            if ($invoice) {
                $lines = $invoice->lines()->get()->groupBy('price_id');

                foreach ($session->items as $item) {
                    $group = $lines[$item->price_id] ?? collect();
                    $discount = min((int) $group->sum('discount_amount'), $item->amount_subtotal);
                    $tax = (int) $group->sum(fn ($line) => array_sum(array_column($line->taxes ?? [], 'amount')));
                    $item->update(['amount_discount' => $discount, 'amount_tax' => $tax, 'amount_total' => $item->amount_subtotal - $discount + (int) $group->sum('tax_amount')]);
                }
            }

            $link?->increment('completed_sessions_count');
            $this->events->record('checkout.session.completed', $session);

            return $session;
        });
    }

    /**
     * Starts the gateway payment for the session's first invoice; null when there is nothing to pay online.
     * $gatewayId is the customer's choice when several gateways can collect it.
     */
    public function startPayment(CheckoutSession $session, ?string $gatewayId = null): ?Payment
    {
        if ($session->payment_status !== 'unpaid' || ! $session->invoice_id) {
            return null;
        }

        $invoice = Invoice::query()->find($session->invoice_id);

        if (! $invoice?->isOpen() || $invoice->amount_remaining <= 0) {
            return null;
        }

        $choices = $this->gateways->choices($invoice->currency, $invoice->amount_remaining);

        if ($choices === []) {
            return null;
        }

        return $this->payments->start($invoice, null, [
            'return_url' => url('/c/pay/'.$session->secret),
            'payment_gateway' => $gatewayId ?? $this->defaultChoice($choices),
        ]);
    }

    /** @return list<GatewayTarget> where the customer of this session can pay (none = merchant-reported payment) */
    public function paymentChoices(CheckoutSession $session): array
    {
        $invoice = $session->invoice_id ? Invoice::query()->find($session->invoice_id) : null;

        return $this->gateways->choices($session->currency, $invoice?->amount_remaining ?? $session->amount_total);
    }

    /** @param  list<GatewayTarget>  $choices */
    private function defaultChoice(array $choices): ?string
    {
        foreach ($choices as $choice) {
            if ($choice->gateway?->is_default) {
                return $choice->gatewayId();
            }
        }

        return $choices[0]->gatewayId();
    }

    /** Invoice observer: the first invoice of a completed session was paid or voided later. */
    public function invoiceUpdated(Invoice $invoice): void
    {
        if (! $invoice->wasChanged('status') || ! in_array($invoice->status, [InvoiceStatus::Paid, InvoiceStatus::Void], true)) {
            return;
        }

        $session = CheckoutSession::query()->where('invoice_id', $invoice->id)->where('payment_status', 'unpaid')->first();

        if (! $session) {
            return;
        }

        if ($invoice->status === InvoiceStatus::Paid) {
            $session->update(['payment_status' => 'paid']);
            $this->events->record('checkout.session.async_payment_succeeded', $session);
        } else {
            // The buyer never paid (the invoice was voided, e.g. when the subscription expired incomplete): the place
            // this session took under the limit of its payment link is given back.
            $session->payment_link_id && PaymentLink::query()->whereKey($session->payment_link_id)
                ->where('completed_sessions_count', '>', 0)->decrement('completed_sessions_count');
            $this->events->record('checkout.session.async_payment_failed', $session);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function assertModeParameters(array $data): void
    {
        $payment = $data['mode'] === 'payment';

        foreach ($payment ? ['subscription_data', 'payment_method_collection'] : ['customer_creation'] as $param) {
            if (isset($data[$param])) {
                throw BillingException::invalid(':param cannot be used in :mode mode.', $param, replace: ['param' => $param, 'mode' => $data['mode']]);
            }
        }
    }

    private function findCustomer(?string $id): ?Customer
    {
        return $id === null ? null : (Customer::query()->find($id) ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $id]));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function subscriptionData(array $data): array
    {
        if (isset($data['trial_period_days'], $data['trial_end'])) {
            throw BillingException::invalid('Specify either trial_period_days or trial_end, not both.', 'subscription_data[trial_end]');
        }

        if (isset($data['trial_end']) && $data['trial_end'] < now()->addHours(48)->getTimestamp()) {
            throw BillingException::invalid('trial_end must be at least 48 hours in the future.', 'subscription_data[trial_end]');
        }

        if (isset($data['billing_cycle_anchor']) && $data['billing_cycle_anchor'] <= now()->getTimestamp()) {
            throw BillingException::invalid('billing_cycle_anchor must be in the future.', 'subscription_data[billing_cycle_anchor]');
        }

        return array_filter($data, fn ($v) => $v !== null && $v !== []);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{coupon?: string, promotion_code?: string}>
     */
    private function validatedDiscounts(array $data): array
    {
        $entries = array_values(array_map(fn (array $e) => array_filter($e, fn ($v) => $v !== null && $v !== ''), $data['discounts'] ?? []));

        if ($entries !== [] && ($data['allow_promotion_codes'] ?? false)) {
            throw BillingException::invalid('allow_promotion_codes cannot be combined with discounts.', 'allow_promotion_codes');
        }

        foreach ($entries as $entry) {
            $source = $this->discounts->resolve($entry['coupon'] ?? null, $entry['promotion_code'] ?? null);
            $valid = $source instanceof PromotionCode ? $source->isActive() : $source->isRedeemable();

            if (! $valid) {
                throw new BillingException('This discount can no longer be redeemed.', param: 'discounts', errorCode: $source instanceof PromotionCode ? 'promotion_code_invalid' : 'coupon_expired');
            }
        }

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>  $lineItems
     * @return array{0: list<array{price: Price, quantity: ?int, adjustable: ?array<string, mixed>, amount: int}>, 1: string} the items and the session currency
     */
    private function resolveItems(array $lineItems, string $mode, ?string $requestedCurrency, ?Customer $customer): array
    {
        $items = [];
        $recurring = [];

        foreach ($lineItems as $line) {
            $price = Price::query()->with('product')->find($line['price']) ?? throw BillingException::noSuch("No such price: ':id'", 'line_items', replace: ['id' => $line['price']]);
            $price->assertUsable();

            if ($price->isMetered() && isset($line['quantity'])) {
                throw BillingException::invalid('quantity cannot be set on metered prices.', 'line_items');
            }

            $quantity = $price->isMetered() ? null : (int) ($line['quantity'] ?? 1);
            $adjustable = $line['adjustable_quantity'] ?? null;

            if ($adjustable && ($adjustable['enabled'] ?? false)) {
                $adjustable = ['enabled' => true, 'minimum' => (int) ($adjustable['minimum'] ?? 0), 'maximum' => (int) ($adjustable['maximum'] ?? 99)];

                if ($adjustable['minimum'] > $adjustable['maximum'] || $quantity > $adjustable['maximum'] || $quantity < $adjustable['minimum']) {
                    throw BillingException::invalid('quantity must lie within adjustable_quantity minimum and maximum.', 'line_items');
                }
            } else {
                $adjustable = null;
            }

            $items[] = ['price' => $price, 'quantity' => $quantity, 'adjustable' => $adjustable, 'amount' => 0, 'tax_rates' => $this->invoices->resolveTaxRates((array) ($line['tax_rates'] ?? []))];

            if ($price->isRecurring()) {
                $recurring[] = $price;
            }
        }

        if ($mode === 'payment') {
            if ($recurring !== []) {
                throw BillingException::invalid('Recurring prices cannot be used in payment mode; use subscription mode.', 'line_items');
            }

            if (count($items) > self::MAX_ITEMS_PER_KIND) {
                throw BillingException::invalid('A payment session may have at most 20 line items.', 'line_items');
            }

            if (count(array_unique(array_map(fn (array $i) => $i['price']->id, $items))) !== count($items)) {
                throw BillingException::invalid('A price may appear only once.', 'line_items');
            }
        } elseif ($recurring === []) {
            throw BillingException::invalid('At least one recurring price is required in subscription mode.', 'line_items');
        }

        if ($mode === 'subscription' && (count($recurring) > self::MAX_ITEMS_PER_KIND || count($items) - count($recurring) > self::MAX_ITEMS_PER_KIND)) {
            throw BillingException::invalid('A session may have at most 20 recurring and 20 one-time line items.', 'line_items');
        }

        if ($mode === 'subscription' && count(array_unique(array_map(fn (Price $p) => $p->id, $recurring))) !== count($recurring)) {
            throw BillingException::invalid('A price may appear only once.', 'line_items');
        }

        foreach ($mode === 'subscription' ? $recurring : [] as $price) {
            if (! $price->sameIntervalAs($recurring[0])) {
                throw new BillingException('All recurring prices must share one billing interval.', param: 'line_items', errorCode: 'price_interval_mismatch');
            }
        }

        // Recurring items first: the subscription's currency and interval come from the first one.
        usort($items, fn ($a, $b) => $b['price']->isRecurring() <=> $a['price']->isRecurring());

        // The customer's currency wins, then the requested one; prices bill in it through their currency_options.
        $currency = $customer?->currency ?? $requestedCurrency ?? $items[0]['price']->currency;

        if ($customer?->currency && $requestedCurrency && $requestedCurrency !== $customer->currency) {
            throw BillingException::invalid('Customer is billed in :currency, not :requested.', 'currency', replace: ['currency' => $customer->currency, 'requested' => $requestedCurrency]);
        }

        foreach ($items as $index => $item) {
            $item['price']->assertCurrency($currency, 'line_items');
            $items[$index]['amount'] = $item['quantity'] === null ? 0 : $item['price']->amountForQuantity($item['quantity'], $currency);
        }

        return [$items, $currency];
    }

    /**
     * What each item adds to the first invoice: nothing for recurring items during a trial, a prorated stub up to a
     * future billing_cycle_anchor, the full amount otherwise.
     *
     * @param  list<array{price: Price, amount: int}>  $items
     * @param  array<string, mixed>  $subscriptionData
     * @return list<int>
     */
    private function dueToday(array $items, array $subscriptionData): array
    {
        $trial = isset($subscriptionData['trial_period_days']) || isset($subscriptionData['trial_end']);
        $anchor = isset($subscriptionData['billing_cycle_anchor']) ? CarbonImmutable::createFromTimestampUTC((int) $subscriptionData['billing_cycle_anchor']) : null;
        $prorate = ($subscriptionData['proration_behavior'] ?? 'create_prorations') === 'create_prorations';

        return array_map(function (array $item) use ($trial, $anchor, $prorate): int {
            $price = $item['price'];

            return match (true) {
                ! $price->isRecurring() => $item['amount'],
                $trial, $anchor && ! $prorate => 0,
                $anchor !== null => $this->prorations->share($item['amount'], new Period($price->recurring_interval->add($anchor, -$price->recurring_interval_count), $anchor), CarbonImmutable::now()),
                default => $item['amount'],
            };
        }, $items);
    }

    /**
     * Estimated discount of each item on what is due today, split pro rata over the items the coupon applies to.
     *
     * @param  list<array{price: Price, amount: int}>  $items
     * @param  list<array<string, string>>  $entries
     * @param  list<int>  $due
     * @return list<int>
     */
    private function estimateDiscounts(array $items, array $entries, array $due, string $currency): array
    {
        $shares = array_fill(0, count($items), 0);

        if ($entries === []) {
            return $shares;
        }

        $source = $this->discounts->resolve($entries[0]['coupon'] ?? null, $entries[0]['promotion_code'] ?? null);
        $coupon = $source instanceof PromotionCode ? $source->coupon : $source;
        $eligible = array_filter($due, fn (int $amount, int $index) => $amount > 0 && $coupon->appliesToProduct($items[$index]['price']->product_id), ARRAY_FILTER_USE_BOTH);
        $base = Amount::sum($eligible);
        $total = $left = $base > 0 ? $coupon->discountFor($base, $currency) : 0;
        $last = array_key_last($eligible);

        foreach ($eligible as $index => $amount) {
            $shares[$index] = $index === $last ? $left : (int) bcdiv(bcmul((string) $total, (string) $amount), (string) $base, 0);
            $left -= $shares[$index];
        }

        return $shares;
    }

    /** expires_at of a new session: 30 minutes to 24 hours from now, 24 hours by default. */
    public function expiry(?int $requested): CarbonImmutable
    {
        if ($requested === null) {
            return CarbonImmutable::now()->addHours(self::MAX_TTL_HOURS);
        }

        $at = CarbonImmutable::createFromTimestampUTC($requested);

        if ($at->lt(now()->addMinutes(self::MIN_TTL_MINUTES)->subMinute()) || $at->gt(now()->addHours(self::MAX_TTL_HOURS)->addMinute())) {
            throw BillingException::invalid('expires_at must be between 30 minutes and 24 hours from now.', 'expires_at');
        }

        return $at;
    }

    /** The row lock serializes completions of one link, so a burst cannot pass its completed_sessions limit. */
    private function lockLink(CheckoutSession $session): ?PaymentLink
    {
        $link = $session->payment_link_id ? PaymentLink::query()->lockForUpdate()->find($session->payment_link_id) : null;

        // A link deactivated after this session was opened no longer sells either.
        if ($link && ! $link->accepting()) {
            throw new BillingException($link->inactive_message ?: __('This payment link is no longer available.'), status: 410, errorCode: $link->limitReached() ? 'payment_link_limit_reached' : 'payment_link_inactive');
        }

        return $link;
    }

    /** @param  array<string, mixed>  $input */
    private function phone(CheckoutSession $session, array $input): ?string
    {
        if (! $session->phone_number_collection) {
            return null;
        }

        return Validator::make($input, ['phone' => ['required', 'string', 'regex:/^\+?[0-9 ()\-.]{5,20}$/']])->validate()['phone'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{address: array<string, ?string>, name: string}|null
     */
    private function shipping(CheckoutSession $session, array $input): ?array
    {
        if (! $session->shipping_allowed_countries) {
            return null;
        }

        $shipping = is_array($input['shipping'] ?? null) ? $input['shipping'] : [];

        if (is_array($shipping['address'] ?? null)) {
            $shipping['address'] = Countries::normalizeAddress($shipping['address']);
        }

        $data = Validator::make(['shipping' => $shipping], [
            'shipping.name' => ['required', 'string', 'max:256'],
            'shipping.address' => ['required', 'array'],
            'shipping.address.line1' => ['required', 'string', 'max:200'],
            'shipping.address.line2' => ['nullable', 'string', 'max:200'],
            'shipping.address.city' => ['required', 'string', 'max:100'],
            'shipping.address.state' => ['nullable', 'string', 'max:100'],
            'shipping.address.postal_code' => ['nullable', 'string', 'max:20'],
            'shipping.address.country' => ['required', 'string', Rule::in($session->shipping_allowed_countries)],
        ], ['shipping.address.country.in' => __('We do not ship to this country.')])->validate()['shipping'];

        $address = $data['address'];

        return ['address' => [
            'city' => $address['city'], 'country' => $address['country'], 'line1' => $address['line1'], 'line2' => $address['line2'] ?? null,
            'postal_code' => $address['postal_code'] ?? null, 'state' => $address['state'] ?? null,
        ], 'name' => $data['name']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{promotions: null, terms_of_service: string}|null
     */
    private function consent(CheckoutSession $session, array $input): ?array
    {
        if ($session->consent_terms_of_service !== 'required') {
            return null;
        }

        Validator::make($input, ['terms_of_service' => ['accepted']], ['terms_of_service.accepted' => __('Please accept the terms of service.')])->validate();

        return ['promotions' => null, 'terms_of_service' => 'accepted'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $shipping  kept on a customer this checkout creates; an existing customer keeps theirs
     */
    private function resolveCustomer(CheckoutSession $session, array $input, ?string $phone = null, ?array $shipping = null): Customer
    {
        $address = $session->billing_address_collection === 'required' ? $this->address((array) ($input['address'] ?? [])) : null;

        if ($session->customer_id) {
            $customer = Customer::query()->find($session->customer_id) ?? throw BillingException::missing('The customer of this session no longer exists.', 'customer');

            return $address ? $this->customers->update($customer, ['address' => $address]) : $customer;
        }

        // customer_creation=if_required: a one-time buyer without a customer is kept as a hidden guest.
        $guest = $session->mode === 'payment' && $session->customer_creation !== 'always';

        $data = Validator::make($input, [
            'email' => [$session->customer_email ? 'nullable' : 'required', 'email', 'max:800'],
            'name' => ['nullable', 'string', 'max:255', 'not_regex:/\p{C}/u'],
        ])->validate();

        return $this->customers->create(array_filter([
            'email' => $session->customer_email ?? $data['email'],
            'name' => $data['name'] ?? null,
            'address' => $address,
            'shipping' => $shipping,
            'phone' => $phone,
            'guest' => $guest ?: null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    private function address(array $address): array
    {
        return Countries::normalizeAddress(Validator::make($address, [
            'line1' => ['required', 'string', 'max:200'],
            'line2' => ['nullable', 'string', 'max:200'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['required', 'string', new CountryCode],
        ])->validate());
    }

    /**
     * @param  array<string, mixed>  $quantities  checkout_session_items id => quantity chosen on the page
     * @return array{0: list<array{price: string, quantity: ?int}>, 1: list<array{price: string, quantity: int}>}
     */
    private function subscriptionLines(CheckoutSession $session, array $quantities): array
    {
        $recurring = [];
        $oneTime = [];

        foreach ($session->items as $item) {
            $quantity = $item->quantity;

            if ($item->adjustable_quantity && isset($quantities[$item->id])) {
                $quantity = (int) $quantities[$item->id];

                if ($quantity < $item->adjustable_quantity['minimum'] || $quantity > $item->adjustable_quantity['maximum']) {
                    throw BillingException::invalid('The chosen quantity is outside the allowed range.', 'quantity');
                }
            }

            if ($quantity === 0) {
                continue;
            }

            if ($item->recurring) {
                $recurring[] = ['price' => $item->price_id, 'quantity' => $quantity, 'tax_rates' => $item->tax_rates ?? []];
            } else {
                $oneTime[] = ['price' => $item->price_id, 'quantity' => $quantity, 'tax_rates' => $item->tax_rates ?? []];
            }
        }

        if ($recurring === [] && ($session->mode !== 'payment' || $oneTime === [])) {
            throw BillingException::invalid('Choose at least one item.', 'quantity');
        }

        return [$recurring, $oneTime];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{price: string, quantity: int}>  $addInvoiceItems
     * @return array<string, mixed>
     */
    private function subscriptionOptions(CheckoutSession $session, array $input, Customer $customer, array $addInvoiceItems): array
    {
        $data = $session->subscription_data ?? [];
        $discounts = $this->sessionDiscounts($session, $input, $customer);

        return array_filter([
            'collection_method' => 'charge_automatically',
            'payment_behavior' => 'default_incomplete',
            'currency' => $session->currency,
            'automatic_tax' => $session->automatic_tax_enabled ? ['enabled' => true] : null,
            'metadata' => $data['metadata'] ?? null,
            'description' => $data['description'] ?? null,
            'trial_period_days' => $data['trial_period_days'] ?? null,
            'trial_end' => $data['trial_end'] ?? null,
            'trial_settings' => $data['trial_settings'] ?? null,
            'billing_cycle_anchor' => $data['billing_cycle_anchor'] ?? null,
            'proration_behavior' => $data['proration_behavior'] ?? null,
            'discounts' => $discounts ?: null,
            'add_invoice_items' => $addInvoiceItems ?: null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The first invoice of a payment session: one-time items on a one-off invoice, finalized and handed to the
     * merchant for collection like a subscription's first invoice.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array{price: string, quantity: int}>  $lines
     */
    private function oneTimeInvoice(CheckoutSession $session, array $input, Customer $customer, array $lines): Invoice
    {
        $invoice = $this->invoices->createDraft($customer, array_filter([
            'currency' => $session->currency,
            'automatic_tax' => $session->automatic_tax_enabled ? ['enabled' => true] : null,
            'discounts' => $this->sessionDiscounts($session, $input, $customer) ?: null,
            'metadata' => $session->metadata,
        ], fn ($v) => $v !== null));

        foreach ($lines as $line) {
            $this->invoiceItems->create($customer, $line + ['invoice' => $invoice->id]);
        }

        $invoice = $this->invoices->finalize($invoice);
        $this->invoices->requestPayment($invoice);

        return $invoice->refresh();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, string>>
     */
    private function sessionDiscounts(CheckoutSession $session, array $input, Customer $customer): array
    {
        $discounts = $session->discounts ?? [];
        $code = $input['promotion_code'] ?? '';

        if (! is_string($code)) {
            throw BillingException::invalid('This promotion code is invalid or has expired.', 'promotion_code');
        }

        $code = trim($code);

        if ($code !== '' && $session->allow_promotion_codes) {
            $promotion = PromotionCode::query()->active()
                ->where('code_normalized', strtolower($code))
                ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $customer->id))
                ->first() ?? throw BillingException::invalid('This promotion code is invalid or has expired.', 'promotion_code');

            $discounts = [['promotion_code' => $promotion->id]];
        }

        return $discounts;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function booleans(array $input): array
    {
        foreach ($input as $key => $value) {
            if ($key === 'metadata') {
                continue;
            }

            if (is_array($value)) {
                $input[$key] = $this->booleans($value);
            } elseif (in_array($key, ['allow_promotion_codes', 'enabled'], true) && in_array($value, ['true', 'false'], true)) {
                $input[$key] = $value === 'true';
            }
        }

        return $input;
    }
}
