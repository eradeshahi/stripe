<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\Gateways\GatewayException;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Support\CheckoutCollection;
use App\Billing\Support\CustomText;
use App\Billing\Support\Patch;
use App\Billing\Support\RedirectUrlGuard;
use App\Http\Rules\Metadata;
use App\Models\CheckoutSession;
use App\Models\PaymentLink;
use App\Models\PaymentLinkItem;
use App\Models\Price;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Payment links: a reusable, public URL that opens a fresh Checkout Session for a fixed set of prices. The session
 * rules (one currency, one interval, quantities) are CheckoutService's; the link only stores the inputs.
 */
class PaymentLinkService
{
    private const MAX_ITEMS = 20;

    private const FIELDS = [
        'line_items', 'active', 'allow_promotion_codes', 'after_completion', 'customer_creation',
        'billing_address_collection', 'payment_method_collection', 'subscription_data', 'metadata', 'currency', 'automatic_tax',
        'restrictions', 'inactive_message', 'custom_text', 'phone_number_collection', 'shipping_address_collection', 'consent_collection',
    ];

    public function __construct(
        private readonly EventRecorder $events,
        private readonly CheckoutService $checkout,
        private readonly RedirectUrlGuard $redirects,
        private readonly GatewayResolver $gateways,
    ) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): PaymentLink
    {
        $input = $this->normalizeInput($input);
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        $data = Validator::validate($input, [
            ...$this->rules(),
            'line_items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'line_items.*.price' => ['required', 'string'],
        ]);

        $items = $this->normalizeItems($data['line_items']);
        $currency = isset($data['currency']) ? strtolower($data['currency']) : null;
        $mode = $this->checkout->modeFor($this->checkoutLines($items));
        $this->assertModeData($mode, $data);
        $this->checkout->validateLineItems($this->checkoutLines($items), $mode, $currency);
        $automaticTax = (bool) ($data['automatic_tax']['enabled'] ?? false);
        $this->assertTaxRates($automaticTax, $items);
        $customText = CustomText::merge(null, $data['custom_text'] ?? []);
        $countries = CheckoutCollection::countries($data['shipping_address_collection'] ?? null);
        $terms = CheckoutCollection::terms($data['consent_collection'] ?? null);
        CheckoutCollection::assertConsistent($customText, $countries, $terms);

        return DB::transaction(function () use ($data, $items, $currency, $mode, $automaticTax, $customText, $countries, $terms): PaymentLink {
            $link = PaymentLink::create([
                'public_token' => PaymentLink::newToken(),
                'active' => (bool) ($data['active'] ?? true),
                'allow_promotion_codes' => (bool) ($data['allow_promotion_codes'] ?? false),
                'after_completion' => $this->afterCompletion($data['after_completion'] ?? null),
                'customer_creation' => $data['customer_creation'] ?? 'if_required',
                'currency' => $currency,
                'automatic_tax_enabled' => $automaticTax,
                'billing_address_collection' => $data['billing_address_collection'] ?? 'auto',
                'payment_method_collection' => $data['payment_method_collection'] ?? 'always',
                'subscription_data' => $mode === 'payment' ? null : ($this->subscriptionData($data['subscription_data'] ?? []) ?: null),
                'metadata' => Metadata::normalize($data['metadata'] ?? null) ?: null,
                'completed_sessions_limit' => $data['restrictions']['completed_sessions']['limit'] ?? null,
                'inactive_message' => $data['inactive_message'] ?? null,
                'custom_text' => $customText,
                'phone_number_collection' => (bool) ($data['phone_number_collection']['enabled'] ?? false),
                'shipping_allowed_countries' => $countries,
                'consent_terms_of_service' => $terms,
            ]);

            foreach ($items as $position => $item) {
                PaymentLinkItem::create($item + ['payment_link_id' => $link->id, 'position' => $position]);
            }

            // After the other validation (inside the transaction, so a refusal stores nothing).
            $this->assertCollectable($items, $currency, $mode === 'payment' || empty($data['subscription_data']['trial_period_days']));
            $this->events->record('payment_link.created', $link->load('items'));

            return $link;
        });
    }

    /**
     * Absent keys stay untouched; metadata merges; line_items may only change quantity and adjustable_quantity of
     * existing items (by id), as in Stripe.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(PaymentLink $link, array $input): PaymentLink
    {
        $input = $this->normalizeInput($input);
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        $data = Validator::validate($input, [
            'line_items' => ['nullable', 'array', 'max:'.self::MAX_ITEMS],
            'line_items.*.id' => ['required', 'string'],
            ...$this->rules(),
        ]);

        return DB::transaction(function () use ($link, $data): PaymentLink {
            $link = PaymentLink::query()->lockForUpdate()->findOrFail($link->id);
            $before = $this->snapshot($link);
            $paidNowBefore = $this->paysNow($link);
            $currencyBefore = $link->currency;
            $wasActive = (bool) $link->active;
            $wasExhausted = $link->limitReached();

            foreach (['active', 'allow_promotion_codes'] as $field) {
                if (isset($data[$field])) {
                    $link->{$field} = (bool) $data[$field];
                }
            }

            if (isset($data['automatic_tax']['enabled'])) {
                $link->automatic_tax_enabled = (bool) $data['automatic_tax']['enabled'];
            }

            foreach (['customer_creation', 'billing_address_collection', 'payment_method_collection'] as $field) {
                if (isset($data[$field])) {
                    $link->{$field} = $data[$field];
                }
            }

            if (isset($data['phone_number_collection']['enabled'])) {
                $link->phone_number_collection = (bool) $data['phone_number_collection']['enabled'];
            }

            if (array_key_exists('inactive_message', $data)) {
                $link->inactive_message = $data['inactive_message'];
            }

            if (Arr::has($data, 'restrictions.completed_sessions.limit')) {
                $link->completed_sessions_limit = $data['restrictions']['completed_sessions']['limit'];
            }

            if (isset($data['custom_text'])) {
                $link->custom_text = CustomText::merge($link->custom_text, $data['custom_text']);
            }

            if (array_key_exists('shipping_address_collection', $data)) {
                $link->shipping_allowed_countries = CheckoutCollection::countries($data['shipping_address_collection']);
            }

            if (array_key_exists('consent_collection', $data)) {
                $link->consent_terms_of_service = CheckoutCollection::terms($data['consent_collection']);
            }

            if ($link->isDirty(['custom_text', 'shipping_allowed_countries', 'consent_terms_of_service'])) {
                CheckoutCollection::assertConsistent($link->custom_text, $link->shipping_allowed_countries, $link->consent_terms_of_service);
            }

            if (isset($data['after_completion'])) {
                $link->after_completion = $this->afterCompletion($data['after_completion']);
            }

            if (isset($data['metadata'])) {
                $link->metadata = Metadata::normalize([...($link->metadata ?? []), ...$data['metadata']]) ?: null;
            }

            if (isset($data['subscription_data'])) {
                $link->subscription_data = $this->mergeSubscriptionData($link->subscription_data ?? [], $data['subscription_data']) ?: null;
            }

            $itemsChanged = isset($data['line_items']) && $this->updateItems($link, $data['line_items']);
            $stored = $this->storedItems($link->items()->get());
            $this->assertTaxRates((bool) $link->automatic_tax_enabled, $stored);

            $lines = $this->checkoutLines($stored);
            $mode = $this->checkout->modeFor($lines);
            $this->assertModeData($mode, $data);

            if (isset($data['currency'])) {
                $link->currency = strtolower($data['currency']);
                $this->checkout->validateLineItems($lines, $mode, $link->currency);
            }

            if ($link->isDirty() || $itemsChanged) {
                $paysNow = $this->paysNow($link, $mode);

                // Re-checked whenever the update makes the link take a payment that was not checked before (reactivation, raising an exhausted limit).
                if ($paysNow && (! $paidNowBefore || $link->currency !== $currencyBefore || ($link->active && (! $wasActive || ($wasExhausted && ! $link->limitReached()))))) {
                    $this->assertCollectable($link->items()->get()->map(fn (PaymentLinkItem $item) => ['price_id' => $item->price_id])->all(), $link->currency, true);
                }

                $link->save();
                $this->events->record('payment_link.updated', $link->load('items'), Patch::previous($before, $this->snapshot($link)));
            }

            return $link;
        });
    }

    /**
     * A new open Checkout Session for the link, pointing back at it. Run inside the link's billing context.
     *
     * @param  array{prefilled_email?: string, client_reference_id?: string, currency?: string}  $prefill  currency: the visitor's choice,
     *                                                                                                     used when every price has an amount in it
     */
    public function checkoutSession(PaymentLink $link, array $prefill = []): CheckoutSession
    {
        $items = $this->checkoutLines($this->storedItems($link->items()->get()));

        $after = $link->after_completion;
        $mode = $this->checkout->modeFor($items);
        $currency = $this->currencyFor($link, $items, $prefill['currency'] ?? null);

        return DB::transaction(function () use ($link, $prefill, $items, $after, $mode, $currency): CheckoutSession {
            $session = $this->checkout->create(array_filter([
                'mode' => $mode,
                'currency' => $currency,
                'customer_creation' => $mode === 'payment' ? $link->customer_creation : null,
                'line_items' => $items,
                'success_url' => $after['type'] === 'redirect' ? $after['redirect']['url'] : $link->url().'/confirmation',
                'cancel_url' => $link->url(),
                'allow_promotion_codes' => $link->allow_promotion_codes,
                'automatic_tax' => $link->automatic_tax_enabled ? ['enabled' => true] : null,
                'billing_address_collection' => $link->billing_address_collection,
                'payment_method_collection' => $mode === 'payment' ? null : $link->payment_method_collection,
                'subscription_data' => $mode === 'payment' ? null : ($link->subscription_data ?: null),
                'metadata' => $link->metadata ?: null,
                'custom_text' => $link->custom_text ?: null,
                'phone_number_collection' => $link->phone_number_collection ? ['enabled' => true] : null,
                'shipping_address_collection' => CheckoutCollection::shippingResource($link->shipping_allowed_countries),
                'consent_collection' => $link->consent_terms_of_service ? ['terms_of_service' => $link->consent_terms_of_service] : null,
                'client_reference_id' => $prefill['client_reference_id'] ?? null,
                'customer_email' => $prefill['prefilled_email'] ?? null,
            ], fn ($v) => $v !== null), linkVisit: true);

            $session->update(['payment_link_id' => $link->id]);

            return $session;
        });
    }

    /**
     * The visitor's currency when every price can bill in it, else the link's own, else null (the first price's).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function currencyFor(PaymentLink $link, array $lines, ?string $chosen): ?string
    {
        $prices = Price::query()->whereIn('id', array_column($lines, 'price'))->get();

        foreach ([$chosen, $link->currency] as $candidate) {
            $candidate = $candidate === null ? null : strtolower($candidate);

            if ($candidate && $prices->every(fn (Price $price) => $price->supportsCurrency($candidate))) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $data */
    private function assertModeData(string $mode, array $data): void
    {
        if ($mode !== 'payment') {
            return;
        }

        foreach (['subscription_data', 'payment_method_collection'] as $param) {
            if (isset($data[$param])) {
                throw BillingException::invalid(':param cannot be set on a link that only sells one-time prices.', $param, replace: ['param' => $param]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'line_items.*' => ['array'],
            'line_items.*.price' => ['required_without:line_items.*.id', 'string'],
            'line_items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'line_items.*.adjustable_quantity' => ['nullable', 'array'],
            'line_items.*.adjustable_quantity.enabled' => ['required_with:line_items.*.adjustable_quantity', 'boolean'],
            'line_items.*.adjustable_quantity.minimum' => ['nullable', 'integer', 'min:0', 'max:999'],
            'line_items.*.adjustable_quantity.maximum' => ['nullable', 'integer', 'min:1', 'max:999'],
            'line_items.*.tax_rates' => ['nullable', 'array', 'max:5'],
            'line_items.*.tax_rates.*' => ['string'],
            'active' => ['nullable', 'boolean'],
            'automatic_tax' => ['nullable', 'array'],
            'automatic_tax.enabled' => ['required_with:automatic_tax', 'boolean'],
            'allow_promotion_codes' => ['nullable', 'boolean'],
            'after_completion' => ['nullable', 'array'],
            'after_completion.type' => ['required_with:after_completion', Rule::in(['redirect', 'hosted_confirmation'])],
            'after_completion.redirect.url' => ['required_if:after_completion.type,redirect', 'string', 'max:2048'],
            'after_completion.hosted_confirmation.custom_message' => ['nullable', 'string', 'max:500'],
            'customer_creation' => ['nullable', Rule::in(['always', 'if_required'])],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'billing_address_collection' => ['nullable', Rule::in(['auto', 'required'])],
            'payment_method_collection' => ['nullable', Rule::in(['always', 'if_required'])],
            'subscription_data' => ['nullable', 'array'],
            'subscription_data.trial_period_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'subscription_data.description' => ['nullable', 'string', 'max:500'],
            'subscription_data.metadata' => ['nullable', new Metadata],
            'subscription_data.trial_settings.end_behavior.missing_payment_method' => ['nullable', Rule::in(['cancel', 'create_invoice', 'pause'])],
            'metadata' => ['nullable', new Metadata],
            'inactive_message' => ['nullable', 'string', 'max:500'],
            'phone_number_collection' => ['nullable', 'array'],
            'phone_number_collection.enabled' => ['required_with:phone_number_collection', 'boolean'],
            'restrictions' => ['nullable', 'array'],
            'restrictions.completed_sessions' => ['nullable', 'array'],
            'restrictions.completed_sessions.limit' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            ...CustomText::rules(),
            ...CheckoutCollection::rules(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{price_id: string, quantity: ?int, adjustable_quantity: ?array<string, mixed>, tax_rates: ?list<string>}>
     */
    private function normalizeItems(array $lines): array
    {
        return array_map(function (array $line): array {
            $price = Price::query()->find($line['price']);
            $metered = $price?->isMetered() ?? false;
            $adjustable = $this->adjustable($line['adjustable_quantity'] ?? null);

            if ($metered && $adjustable) {
                throw BillingException::invalid('adjustable_quantity cannot be set on metered prices.', 'line_items');
            }

            return [
                'price_id' => $line['price'],
                'quantity' => $metered ? ($line['quantity'] ?? null) : (int) ($line['quantity'] ?? 1),
                'adjustable_quantity' => $adjustable,
                'tax_rates' => array_values(array_unique($line['tax_rates'] ?? [])) ?: null,
            ];
        }, array_values($lines));
    }

    /**
     * @param  array<string, mixed>|null  $adjustable
     * @return array{enabled: true, minimum: int, maximum: int}|null
     */
    private function adjustable(?array $adjustable): ?array
    {
        if (! ($adjustable['enabled'] ?? false)) {
            return null;
        }

        return ['enabled' => true, 'minimum' => (int) ($adjustable['minimum'] ?? 0), 'maximum' => (int) ($adjustable['maximum'] ?? 99)];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return bool whether an item changed
     */
    private function updateItems(PaymentLink $link, array $lines): bool
    {
        $items = $link->items()->get()->keyBy('id');

        foreach ($lines as $line) {
            $item = $items[$line['id']] ?? throw BillingException::noSuch("No such line item: ':id'", 'line_items', replace: ['id' => $line['id']]);

            if (isset($line['price']) && $line['price'] !== $item->price_id) {
                throw BillingException::invalid('The price of a line item cannot be changed; create a new payment link.', 'line_items');
            }

            if (array_key_exists('adjustable_quantity', $line)) {
                $adjustable = $this->adjustable($line['adjustable_quantity']);

                if ($adjustable && $item->quantity === null) {
                    throw BillingException::invalid('adjustable_quantity cannot be set on metered prices.', 'line_items');
                }

                $item->adjustable_quantity = $adjustable;
            }

            if (array_key_exists('tax_rates', $line)) {
                $item->tax_rates = array_values(array_unique($line['tax_rates'] ?? [])) ?: null;
            }

            if (isset($line['quantity'])) {
                if ($item->quantity === null) {
                    throw BillingException::invalid('quantity cannot be set on metered prices.', 'line_items');
                }

                $item->quantity = (int) $line['quantity'];
            }
        }

        $lines = $this->checkoutLines($this->storedItems($items->values()));
        $this->checkout->validateLineItems($lines, $this->checkout->modeFor($lines), $link->currency);

        $dirty = $items->filter->isDirty();
        $dirty->each->save();

        return $dirty->isNotEmpty();
    }

    /**
     * @param  Collection<int, PaymentLinkItem>  $items
     * @return list<array{price_id: string, quantity: ?int, adjustable_quantity: ?array<string, mixed>, tax_rates: ?list<string>}>
     */
    private function storedItems(Collection $items): array
    {
        return $items->map(fn (PaymentLinkItem $item) => [
            'price_id' => $item->price_id, 'quantity' => $item->quantity, 'adjustable_quantity' => $item->adjustable_quantity, 'tax_rates' => $item->tax_rates,
        ])->values()->all();
    }

    /** @param  list<array<string, mixed>>  $items */
    private function assertTaxRates(bool $automaticTax, array $items): void
    {
        if ($automaticTax && array_filter(array_column($items, 'tax_rates'))) {
            throw BillingException::invalid('tax_rates cannot be combined with automatic_tax.', 'line_items');
        }
    }

    /**
     * A link whose sessions take a payment right away needs a gateway for its currency; a trial link does not.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function assertCollectable(array $items, ?string $currency, bool $paysNow): void
    {
        $prices = Price::query()->whereIn('id', array_column($items, 'price_id'))->get();
        $currency ??= $prices->firstWhere('id', $items[0]['price_id'] ?? null)?->currency;
        $paysNow = $paysNow && $prices->contains(fn (Price $price) => ! $price->isMetered());

        if ($paysNow && $currency !== null && ! $this->gateways->canCollect($currency)) {
            throw GatewayException::unavailable('No payment gateway can collect '.strtoupper($currency).' payments, so this link could not be paid. Connect a payment gateway first, or add a trial.');
        }
    }

    private function paysNow(PaymentLink $link, ?string $mode = null): bool
    {
        $mode ??= $this->checkout->modeFor($this->checkoutLines($this->storedItems($link->items()->get())));

        return $mode === 'payment' || empty($link->subscription_data['trial_period_days']);
    }

    private function checkoutLines(array $items): array
    {
        return array_map(fn (array $item) => array_filter([
            'price' => $item['price_id'], 'quantity' => $item['quantity'], 'adjustable_quantity' => $item['adjustable_quantity'], 'tax_rates' => $item['tax_rates'] ?? null,
        ], fn ($v) => $v !== null), $items);
    }

    /**
     * @param  array<string, mixed>|null  $input
     * @return array<string, mixed>
     */
    private function afterCompletion(?array $input): array
    {
        if (($input['type'] ?? 'hosted_confirmation') === 'redirect') {
            return ['type' => 'redirect', 'redirect' => ['url' => $this->redirects->assert($input['redirect']['url'], 'after_completion[redirect][url]')]];
        }

        return ['type' => 'hosted_confirmation', 'hosted_confirmation' => ['custom_message' => $input['hosted_confirmation']['custom_message'] ?? null]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function subscriptionData(array $data): array
    {
        $data['metadata'] = Metadata::normalize($data['metadata'] ?? null);

        return array_filter($data, fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function mergeSubscriptionData(array $current, array $changes): array
    {
        $metadata = isset($changes['metadata']) ? Metadata::normalize([...($current['metadata'] ?? []), ...$changes['metadata']]) : ($current['metadata'] ?? []);
        unset($changes['metadata']);

        return $this->subscriptionData([...$current, ...$changes, 'metadata' => $metadata]);
    }

    /**
     * Form bodies send booleans as strings and unset a value with an empty string.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeInput(array $input): array
    {
        $input = CheckoutCollection::prepare($this->booleans($input));

        foreach (is_array($input['line_items'] ?? null) ? $input['line_items'] : [] as $i => $line) {
            if (is_array($line) && ($line['tax_rates'] ?? null) === '') {
                $input['line_items'][$i]['tax_rates'] = [];
            }
        }

        if (array_key_exists('custom_text', $input)) {
            $input['custom_text'] = CustomText::prepare($input['custom_text']);
        }

        if (array_key_exists('inactive_message', $input) && $input['inactive_message'] === '') {
            $input['inactive_message'] = null;
        }

        // An empty string unsets the limit at any depth, as in Stripe.
        if (array_key_exists('restrictions', $input) && $input['restrictions'] === '') {
            $input['restrictions'] = ['completed_sessions' => ['limit' => null]];
        }

        if (is_array($input['restrictions'] ?? null) && ($input['restrictions']['completed_sessions'] ?? null) === '') {
            $input['restrictions']['completed_sessions'] = ['limit' => null];
        }

        if (is_array($input['restrictions']['completed_sessions'] ?? null) && ($input['restrictions']['completed_sessions']['limit'] ?? null) === '') {
            $input['restrictions']['completed_sessions']['limit'] = null;
        }

        if (is_array($input['subscription_data'] ?? null)) {
            foreach (['trial_period_days', 'description'] as $key) {
                if (($input['subscription_data'][$key] ?? null) === '') {
                    $input['subscription_data'][$key] = null;
                }
            }
        }

        return $input;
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
            } elseif (in_array($key, ['active', 'allow_promotion_codes', 'enabled'], true) && in_array($value, ['true', 'false'], true)) {
                $input[$key] = $value === 'true';
            }
        }

        return $input;
    }

    /** @return array<string, mixed> */
    private function snapshot(PaymentLink $link): array
    {
        return json_decode(json_encode($link->toResource()->resolve()), true);
    }
}
