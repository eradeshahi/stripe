<?php

namespace App\Billing\Services;

use App\Billing\Enums\CollectionMethod;
use App\Billing\Enums\CouponDuration;
use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Amount;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Patch;
use App\Billing\Support\QuoteTerms;
use App\Billing\Support\Sequences;
use App\Http\Rules\Metadata;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\PromotionCode;
use App\Models\Quote;
use App\Models\QuoteLineItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Quotes (Stripe Quotes API). A quote is priced like the first invoice it would turn into, nothing is billed or
 * redeemed until it is accepted; accepting creates the subscription and/or a one-off invoice.
 * Finalizing locks what the totals depend on (product names, tax rates, discounts) into `locked_terms`, and accepting
 * bills from that snapshot, so later catalog, tax or coupon changes cannot move the invoice away from the quote.
 */
class QuoteService
{
    private const FIELDS = [
        'customer', 'line_items', 'discounts', 'collection_method', 'days_until_due', 'invoice_settings', 'subscription_data',
        'header', 'description', 'footer', 'expires_at', 'metadata', 'from_quote', 'automatic_tax',
    ];

    private const SUBSCRIPTION_DATA = ['description', 'trial_period_days', 'effective_date', 'metadata'];

    private const PRICE_DATA = ['currency', 'product', 'unit_amount', 'unit_amount_decimal', 'recurring', 'tax_behavior'];

    private const MAX_PER_KIND = 20;

    private const DEFAULT_TTL_DAYS = 30;

    private const MAX_TTL_DAYS = 365;

    private const WILL_EXPIRE_DAYS = 3;

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly InvoiceService $invoices,
        private readonly InvoiceItemService $items,
        private readonly InvoiceCalculator $calculator,
        private readonly AutomaticTaxService $automaticTax,
        private readonly DiscountService $discounts,
        private readonly PriceService $prices,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
    ) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): Quote
    {
        $data = $this->validated($input);
        $revision = $this->isRevision($data);
        $source = $this->revisionSource($data, $revision);
        $customerId = $data['customer'] ?? $source?->customer_id
            ?? throw new BillingException('Missing required param: customer.', param: 'customer', errorCode: 'parameter_missing');

        if ($source && $customerId !== $source->customer_id) {
            throw BillingException::invalid('A revision must be for the same customer as the quote it revises.', 'customer');
        }

        $customer = $this->customer($customerId);
        $expiresAt = $this->expiry($data['expires_at'] ?? null);
        $state = $this->state($source ? $this->stateOf($source) : [], $data);

        if ($state['specs'] === []) {
            throw new BillingException('Missing required param: line_items.', param: 'line_items', errorCode: 'parameter_missing');
        }

        return DB::transaction(function () use ($customer, $expiresAt, $state, $source, $revision): Quote {
            $built = $this->build($customer, $state);

            $quote = Quote::create($this->attributes($state, $built) + [
                'customer_id' => $customer->id,
                'status' => 'draft',
                'expires_at' => $expiresAt,
                'from_quote_id' => $source?->id,
                'from_quote_is_revision' => $source !== null && $revision,
                'root_quote_id' => $source && $revision ? ($source->root_quote_id ?? $source->id) : null,
            ]);

            $this->storeLines($quote, $built);
            $this->events->record('quote.created', $quote->refresh());

            return $quote->load('lineItems');
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(Quote $quote, array $input): Quote
    {
        $data = $this->validated($input);

        if (isset($data['from_quote'])) {
            throw BillingException::invalid('from_quote can only be set when a quote is created.', 'from_quote');
        }

        $quote = $this->live($quote);

        return DB::transaction(function () use ($quote, $data): Quote {
            $quote = $this->lock($quote);
            $this->assertDraft($quote, 'updated');

            if (isset($data['customer']) && $data['customer'] !== $quote->customer_id) {
                throw BillingException::invalid('The customer of a quote cannot be changed.', 'customer');
            }

            $customer = $this->customer($quote->customer_id);
            $state = $this->state($this->stateOf($quote), $data);
            $built = $this->build($customer, $state);

            $changes = $this->attributes($state, $built) + ['customer_id' => $customer->id];

            if (! empty($data['expires_at'])) {
                $changes['expires_at'] = $this->expiry($data['expires_at']);
            }

            $quote->update($changes);
            $quote->lineItems()->delete();
            $this->storeLines($quote, $built);

            return $quote->refresh()->load('lineItems');
        });
    }

    /**
     * Prices the quote again (a coupon may have lapsed, a price been archived), numbers it and opens it for the customer.
     *
     * @param  array<string, mixed>  $input  expires_at
     */
    public function finalize(Quote $quote, array $input = []): Quote
    {
        CouponService::rejectUnknownParameters($input, ['expires_at']);
        $data = Validator::validate($input, ['expires_at' => ['nullable', 'integer']]);
        $quote = $this->live($quote);

        return DB::transaction(function () use ($quote, $data): Quote {
            $root = $this->lockFamily($quote);
            $quote = $this->lock($quote);
            $this->assertDraft($quote, 'finalized');

            $expiresAt = isset($data['expires_at']) ? $this->expiry($data['expires_at']) : $quote->expires_at;
            $state = $this->stateOf($quote);
            $customer = $this->customer($quote->customer_id);
            $state['automatic_tax'] && $this->automaticTax->assertLocation($customer);
            $built = $this->build($customer, $state);

            $quote->update($this->attributes($state, $built) + [
                'locked_terms' => $this->lockedTerms($customer, $state, $built),
                'status' => 'open',
                'number' => $root ? $this->revisionNumber($root) : $this->nextNumber(),
                'hosted_token' => rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '='),
                'expires_at' => $expiresAt,
                'finalized_at' => now(),
            ]);
            $quote->lineItems()->delete();
            $this->storeLines($quote, $built);

            $this->events->record('quote.finalized', $quote->refresh());
            // Only one quote of a revision chain is open at a time.
            $root && $this->cancelFamily($root, $quote, ['open']);

            return $quote->load('lineItems');
        });
    }

    public function cancel(Quote $quote): Quote
    {
        return DB::transaction(function () use ($quote): Quote {
            $quote = $this->lock($quote);

            if (! in_array($quote->status, ['draft', 'open'], true)) {
                throw new BillingException('Quote :id is :status; only draft and open quotes can be canceled.', errorCode: 'quote_not_cancelable', replace: ['id' => $quote->id, 'status' => $quote->status]);
            }

            return $this->markCanceled($quote);
        });
    }

    /** Cancels a draft or open quote whose expires_at has passed (a quote has no separate expired status); a no-op otherwise. */
    public function refresh(Quote $quote): Quote
    {
        if (! $quote->hasLapsed()) {
            return $quote;
        }

        return DB::transaction(function () use ($quote): Quote {
            $locked = $this->lock($quote);

            return $locked->hasLapsed() ? $this->markCanceled($locked) : $locked;
        });
    }

    /**
     * Accepting creates the subscription (recurring lines, with subscription_data and the discounts; one-time lines ride
     * on its first invoice) or, for a quote without recurring lines, a finalized one-off invoice.
     */
    public function accept(Quote $quote): Quote
    {
        $quote = $this->live($quote);

        if (! $quote->isOpen()) {
            throw new BillingException('Quote :id is :status; only open quotes can be accepted.', errorCode: 'quote_not_open', replace: ['id' => $quote->id, 'status' => $quote->status]);
        }

        return DB::transaction(function () use ($quote): Quote {
            $root = $this->lockFamily($quote);
            $quote = $this->lock($quote);

            if (! $quote->isOpen()) {
                throw new BillingException('Quote :id is :status; only open quotes can be accepted.', errorCode: 'quote_not_open', replace: ['id' => $quote->id, 'status' => $quote->status]);
            }

            $customer = Customer::query()->find($quote->customer_id)
                ?? throw new BillingException('The customer of quote :id no longer exists, so it cannot be accepted.', param: 'customer', errorCode: 'quote_customer_unavailable', replace: ['id' => $quote->id]);
            $lines = $quote->lineItems()->get();

            // Archived prices and products still bill their locked terms; only a price that is gone cannot.
            $gone = $lines->pluck('price_id')->unique()->diff(Price::query()->whereIn('id', $lines->pluck('price_id'))->pluck('id'));

            if ($gone->isNotEmpty()) {
                throw new BillingException('Quote :id cannot be accepted: price :price no longer exists.', param: 'line_items', errorCode: 'quote_price_unavailable', replace: ['id' => $quote->id, 'price' => $gone->first()]);
            }

            $inline = $lines->where('inline_price', true)->pluck('price_id')->all();

            // Throwaway prices are inactive so they stay out of the catalog; the services only take active ones.
            $inline && Price::query()->whereKey($inline)->update(['active' => true]);

            $terms = $quote->locked_terms;

            if ($terms && $terms['tax_exempt'] !== $this->invoices->isTaxExempt($customer)) {
                throw new BillingException("The customer's tax exemption changed since this quote was finalized; create a new quote.", errorCode: 'quote_tax_status_changed');
            }

            try {
                [$subscription, $invoice] = QuoteTerms::using($terms, fn () => $lines->contains('recurring', true)
                    ? $this->startSubscription($quote, $customer, $lines)
                    : [null, $this->billOnce($quote, $customer, $lines)]);
            } finally {
                $inline && Price::query()->whereKey($inline)->update(['active' => false]);
            }

            $quote->update([
                'status' => 'accepted',
                'accepted_at' => now(),
                'subscription_id' => $subscription?->id,
                'invoice_id' => $invoice?->id,
            ]);
            $this->events->record('quote.accepted', $quote->refresh());
            // Accepting one quote of a revision chain cancels every other revision, drafts included.
            $this->cancelFamily($root ?? $quote, $quote, ['draft', 'open']);

            return $quote->load('lineItems');
        });
    }

    /** Engine step (inside a billing context): draft and open quotes past expires_at become canceled. */
    public function expireDue(): int
    {
        $due = Quote::query()->whereIn('status', ['draft', 'open'])->where('expires_at', '<=', now())->pluck('id');

        foreach ($due as $id) {
            try {
                $this->refresh(Quote::query()->findOrFail($id));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $due->count();
    }

    /** Engine step: quote.will_expire once, three days before an open quote lapses. */
    public function notifyExpiring(): int
    {
        $ids = Quote::query()->where('status', 'open')->whereNull('will_expire_notified_at')
            ->where('expires_at', '>', now())->where('expires_at', '<=', now()->addDays(self::WILL_EXPIRE_DAYS))->pluck('id');

        foreach ($ids as $id) {
            try {
                DB::transaction(function () use ($id): void {
                    $quote = Quote::query()->lockForUpdate()->find($id);

                    if ($quote?->isOpen() && ! $quote->will_expire_notified_at) {
                        $quote->update(['will_expire_notified_at' => now()]);
                        $this->events->record('quote.will_expire', $quote);
                    }
                });
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $ids->count();
    }

    private function startSubscription(Quote $quote, Customer $customer, $lines): array
    {
        $data = $quote->subscription_data ?? [];
        $effective = $this->effectiveDate($data);
        $recurring = $lines->where('recurring', true)->map(fn (QuoteLineItem $l) => ['price' => $l->price_id, 'quantity' => $l->quantity])->values()->all();
        $oneTime = $lines->where('recurring', false)->map(fn (QuoteLineItem $l) => ['price' => $l->price_id, 'quantity' => $l->quantity ?? 1])->values()->all();
        $sendInvoice = $quote->collection_method === CollectionMethod::SendInvoice->value;

        $subscription = $this->subscriptions->create($customer, $recurring, array_filter([
            'collection_method' => $quote->collection_method,
            'days_until_due' => $sendInvoice ? $quote->days_until_due : null,
            'payment_behavior' => 'default_incomplete',
            'description' => $data['description'] ?? null,
            'metadata' => $data['metadata'] ?? null,
            'trial_period_days' => $data['trial_period_days'] ?? null,
            'trial_end' => $effective?->getTimestamp(),
            'discounts' => $quote->discounts ?: null,
            'add_invoice_items' => $oneTime ?: null,
            'automatic_tax' => $quote->automatic_tax_enabled ? ['enabled' => true] : null,
        ], fn ($value) => $value !== null));

        $invoice = $subscription->latest_invoice_id ? Invoice::query()->find($subscription->latest_invoice_id) : null;

        return [$subscription, $invoice];
    }

    private function billOnce(Quote $quote, Customer $customer, $lines): Invoice
    {
        $sendInvoice = $quote->collection_method === CollectionMethod::SendInvoice->value;

        $invoice = $this->invoices->createDraft($customer, array_filter([
            'collection_method' => $quote->collection_method,
            'days_until_due' => $sendInvoice ? $quote->days_until_due : null,
            'currency' => $quote->currency,
            'automatic_tax' => $quote->automatic_tax_enabled ? ['enabled' => true] : null,
        ], fn ($value) => $value !== null));

        QuoteTerms::taxRates() === null || $invoice->update(['default_tax_rates' => QuoteTerms::taxRates() ?: null]);

        foreach ($lines as $line) {
            $this->items->create($customer, array_filter([
                'invoice' => $invoice->id, 'price' => $line->price_id, 'quantity' => $line->quantity ?? 1, 'description' => QuoteTerms::name($line->price_id),
            ], fn ($value) => $value !== null));
        }

        if ($quote->discounts) {
            $this->invoices->update($invoice->refresh(), ['discounts' => $quote->discounts]);
        }

        $invoice = $this->invoices->finalize($invoice->refresh());
        $this->invoices->requestPayment($invoice);

        return $invoice->refresh();
    }

    private function markCanceled(Quote $quote): Quote
    {
        $quote->update(['status' => 'canceled', 'canceled_at' => now()]);
        $this->events->record('quote.canceled', $quote);

        return $quote;
    }

    private function lock(Quote $quote): Quote
    {
        return Quote::query()->lockForUpdate()->findOrFail($quote->id);
    }

    /** Lapsed quotes are canceled on touch; acting on one answers quote_expired. */
    private function live(Quote $quote): Quote
    {
        $quote = $this->refresh($quote);

        if ($quote->status === 'canceled' && $quote->canceled_at && $quote->expires_at->lte($quote->canceled_at)) {
            throw new BillingException('This quote has expired.', errorCode: 'quote_expired');
        }

        return $quote;
    }

    /** Locks the first quote of the revision chain (null when $quote is not a revision), which serializes the chain. */
    private function lockFamily(Quote $quote): ?Quote
    {
        return $quote->root_quote_id ? Quote::query()->lockForUpdate()->find($quote->root_quote_id) : null;
    }

    /** @param  list<string>  $statuses */
    private function cancelFamily(Quote $root, Quote $keep, array $statuses): void
    {
        Quote::query()->where(fn ($q) => $q->whereKey($root->id)->orWhere('root_quote_id', $root->id))
            ->whereKeyNot($keep->id)->whereIn('status', $statuses)->lockForUpdate()->get()
            ->each(fn (Quote $quote) => $this->markCanceled($quote));
    }

    private function assertDraft(Quote $quote, string $verb): void
    {
        if (! $quote->isDraft()) {
            throw new BillingException('Quote :id is :status; only draft quotes can be :verb.', errorCode: 'quote_not_draft', replace: ['id' => $quote->id, 'status' => $quote->status, 'verb' => $verb]);
        }
    }

    private function customer(string $id): Customer
    {
        return Customer::query()->find($id) ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $id]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validated(array $input): array
    {
        CouponService::rejectUnknownParameters($input, self::FIELDS);

        $data = Validator::validate($input, [
            'customer' => ['nullable', 'string'],
            'line_items' => ['nullable', 'array', 'max:'.(self::MAX_PER_KIND * 2)],
            'line_items.*' => ['array'],
            'line_items.*.price' => ['nullable', 'string'],
            'line_items.*.price_data' => ['nullable', 'array'],
            'line_items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'discounts' => ['nullable', 'array', 'max:5'],
            'discounts.*' => ['array'],
            'discounts.*.coupon' => ['nullable', 'string'],
            'discounts.*.promotion_code' => ['nullable', 'string'],
            'collection_method' => ['nullable', Rule::in(['charge_automatically', 'send_invoice'])],
            'days_until_due' => ['nullable', 'integer', 'min:1', 'max:365'],
            'invoice_settings' => ['nullable', 'array'],
            'invoice_settings.days_until_due' => ['nullable', 'integer', 'min:1', 'max:365'],
            'subscription_data' => ['nullable', 'array'],
            'subscription_data.description' => ['nullable', 'string', 'max:500'],
            'subscription_data.trial_period_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'subscription_data.effective_date' => ['nullable', 'integer'],
            'subscription_data.metadata' => ['nullable', new Metadata],
            'header' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:500'],
            'footer' => ['nullable', 'string', 'max:500'],
            'expires_at' => ['nullable', 'integer'],
            'metadata' => ['nullable', new Metadata],
            'automatic_tax' => ['nullable', 'array'],
            'automatic_tax.enabled' => ['required_with:automatic_tax', Rule::in([true, false, 'true', 'false', 1, 0, '1', '0'])],
            'from_quote' => ['nullable', 'array'],
            'from_quote.quote' => ['required_with:from_quote', 'string'],
            'from_quote.is_revision' => ['nullable', Rule::in([true, false, 'true', 'false', 1, 0, '1', '0'])],
        ]);

        $this->rejectUnknownKeys($input['subscription_data'] ?? [], self::SUBSCRIPTION_DATA, 'subscription_data');
        $this->rejectUnknownKeys($input['invoice_settings'] ?? [], ['days_until_due'], 'invoice_settings');
        $this->rejectUnknownKeys($input['from_quote'] ?? [], ['quote', 'is_revision'], 'from_quote');
        $this->rejectUnknownKeys($input['automatic_tax'] ?? [], ['enabled'], 'automatic_tax');

        foreach ($data['line_items'] ?? [] as $i => $line) {
            $this->rejectUnknownKeys($line, ['price', 'price_data', 'quantity'], "line_items[{$i}]");
            $this->rejectUnknownKeys($line['price_data'] ?? [], self::PRICE_DATA, "line_items[{$i}][price_data]");

            if (isset($line['price']) === isset($line['price_data'])) {
                throw BillingException::invalid('Each line item needs exactly one of price and price_data.', "line_items[{$i}]");
            }
        }

        if (isset($data['days_until_due'], $data['invoice_settings']['days_until_due']) && $data['days_until_due'] !== $data['invoice_settings']['days_until_due']) {
            throw BillingException::invalid('days_until_due and invoice_settings[days_until_due] disagree.', 'days_until_due');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  list<string>  $allowed
     */
    private function rejectUnknownKeys(array $given, array $allowed, string $parent): void
    {
        foreach (array_keys($given) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new BillingException('Received unknown parameter: :parent[:key]', param: "{$parent}[{$key}]", errorCode: 'parameter_unknown', replace: ['parent' => $parent, 'key' => $key]);
            }
        }
    }

    /** @param  array<string, mixed>  $data */
    private function isRevision(array $data): bool
    {
        return filter_var($data['from_quote']['is_revision'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A revision needs an open quote; a plain copy can be made of any quote that is not canceled.
     *
     * @param  array<string, mixed>  $data
     */
    private function revisionSource(array $data, bool $revision): ?Quote
    {
        if (! isset($data['from_quote'])) {
            return null;
        }

        $source = $this->refresh(Quote::query()->find($data['from_quote']['quote'])
            ?? throw BillingException::noSuch("No such quote: ':id'", 'from_quote', replace: ['id' => $data['from_quote']['quote']]));

        if ($revision && ! $source->isOpen()) {
            throw new BillingException('Quote :id is :status; only open quotes can be revised.', param: 'from_quote', errorCode: 'quote_not_open', replace: ['id' => $source->id, 'status' => $source->status]);
        }

        if ($source->status === 'canceled') {
            throw new BillingException('Quote :id is canceled and cannot be copied.', param: 'from_quote', errorCode: 'quote_not_open', replace: ['id' => $source->id]);
        }

        return $source;
    }

    /**
     * What the quote is made of, in input form: the base for an update, a revision or a finalize.
     *
     * @return array<string, mixed>
     */
    private function stateOf(Quote $quote): array
    {
        return [
            'specs' => $quote->lineItems()->get()->map(fn (QuoteLineItem $l) => array_filter([
                'price' => $l->price_id, 'quantity' => $l->quantity, 'inline' => $l->inline_price,
            ], fn ($v) => $v !== null))->all(),
            'discounts' => $quote->discounts ?? [],
            'automatic_tax' => (bool) $quote->automatic_tax_enabled,
            'collection_method' => $quote->collection_method,
            'days_until_due' => $quote->days_until_due,
            'subscription_data' => $quote->subscription_data ?? [],
            'header' => $quote->header,
            'description' => $quote->description,
            'footer' => $quote->footer,
            'metadata' => $quote->metadata ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function state(array $base, array $data): array
    {
        $state = $base + [
            'specs' => [], 'discounts' => [], 'automatic_tax' => false, 'collection_method' => 'charge_automatically', 'days_until_due' => null,
            'subscription_data' => [], 'header' => null, 'description' => null, 'footer' => null, 'metadata' => [],
        ];

        if (array_key_exists('line_items', $data)) {
            $state['specs'] = array_map(fn (array $line) => array_filter([
                'price' => $line['price'] ?? null, 'price_data' => $line['price_data'] ?? null, 'quantity' => $line['quantity'] ?? null,
            ], fn ($v) => $v !== null), $data['line_items'] ?? []);
        }

        if (array_key_exists('discounts', $data)) {
            $state['discounts'] = array_values(array_map(fn (array $e) => array_filter($e, fn ($v) => $v !== null && $v !== ''), $data['discounts'] ?? []));
        }

        if (isset($data['automatic_tax']['enabled'])) {
            $state['automatic_tax'] = filter_var($data['automatic_tax']['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['header', 'description', 'footer'] as $key) {
            if (array_key_exists($key, $data)) {
                $state[$key] = $data[$key];
            }
        }

        if (array_key_exists('collection_method', $data) && $data['collection_method'] !== null) {
            $state['collection_method'] = $data['collection_method'];
        }

        $days = $data['days_until_due'] ?? $data['invoice_settings']['days_until_due'] ?? null;

        if ($days !== null) {
            $state['days_until_due'] = $days;
        } elseif (array_key_exists('days_until_due', $data) || array_key_exists('invoice_settings', $data)) {
            $state['days_until_due'] = null;
        }

        if ($state['collection_method'] === 'charge_automatically') {
            if ($days !== null) {
                throw BillingException::invalid('days_until_due is only valid with collection_method=send_invoice.', 'days_until_due');
            }

            $state['days_until_due'] = null;
        }

        if (array_key_exists('subscription_data', $data)) {
            $given = $data['subscription_data'] ?? [];
            $current = $given === [] ? [] : $state['subscription_data'];
            $metadata = array_key_exists('metadata', $given) ? Patch::metadata($current['metadata'] ?? null, $given['metadata']) : ($current['metadata'] ?? []);
            $state['subscription_data'] = array_filter(
                array_merge($current, $given, ['metadata' => $metadata]),
                fn ($v) => $v !== null && $v !== '' && $v !== [],
            );
        }

        if (isset($state['subscription_data']['trial_period_days'], $state['subscription_data']['effective_date'])) {
            throw BillingException::invalid('Specify either trial_period_days or effective_date, not both.', 'subscription_data[effective_date]');
        }

        if (array_key_exists('metadata', $data)) {
            $state['metadata'] = Patch::metadata($state['metadata'], $data['metadata']);
        }

        return $state;
    }

    /**
     * Resolves and prices the lines the way the first invoice would show them.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function build(Customer $customer, array $state): array
    {
        $lines = $this->resolveLines($state['specs']);
        $currency = $lines[0]['price']->currency;
        $this->invoices->assertCurrency($customer, $currency);

        $data = $state['subscription_data'];
        $hasRecurring = collect($lines)->contains('recurring', true);

        if (! $hasRecurring && $data !== [] && array_diff(array_keys($data), ['metadata']) !== []) {
            throw BillingException::invalid('subscription_data needs at least one recurring price.', 'subscription_data');
        }

        if (isset($data['effective_date']) && ($data['effective_date'] <= now()->getTimestamp() || $data['effective_date'] > now()->addYears(2)->getTimestamp())) {
            throw BillingException::invalid('effective_date must be in the future and at most two years away.', 'subscription_data[effective_date]');
        }

        $discounts = $this->resolveDiscounts($state['discounts'], $customer, $currency);
        $deferred = isset($data['trial_period_days']) || isset($data['effective_date']);
        $taxExempt = $this->invoices->isTaxExempt($customer);
        $autoRates = $state['automatic_tax'] ? $this->automaticRates($lines, $customer, $currency) : null;
        $rates = $autoRates === null ? $this->invoices->defaultTaxRates(null, $customer) : [];
        $compute = fn (array $subset, array $with) => $this->calculator->compute(
            array_map(fn (array $line) => ['amount' => $line['amount'], 'product_id' => $line['price']->product_id, 'discountable' => $line['amount'] > 0]
                + ($autoRates === null ? [] : ['tax_rate_ids' => array_filter([$autoRates[$line['price']->id]])]), $subset),
            $with, $currency, $rates, $taxExempt,
        );

        $full = $compute($lines, $discounts);
        $upfrontLines = array_map(fn (array $line) => $deferred && $line['recurring'] ? ['amount' => 0] + $line : $line, $lines);
        $upfront = $compute($upfrontLines, $discounts);

        $recurringIndexes = array_keys(array_filter($lines, fn (array $line) => $line['recurring']));
        $recurring = null;

        if ($recurringIndexes) {
            $reference = $lines[$recurringIndexes[0]]['price'];
            $repeating = array_values(array_filter($discounts, fn (Discount $d) => $d->coupon->duration !== CouponDuration::Once));
            $recurring = [
                'result' => $compute(array_map(fn (int $i) => $lines[$i], $recurringIndexes), $repeating),
                'interval' => $reference->recurring_interval->value,
                'interval_count' => (int) $reference->recurring_interval_count,
            ];
        }

        $taxStatus = $autoRates === null ? null : $this->automaticTax->status($customer);

        return compact('lines', 'currency', 'full', 'upfront', 'upfrontLines', 'recurring', 'autoRates', 'taxStatus');
    }

    /**
     * The automatic tax rate each price is charged at for this customer today (null = untaxed).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, ?string>
     */
    private function automaticRates(array $lines, Customer $customer, string $currency): array
    {
        $rows = array_map(fn (array $line) => ['amount' => $line['amount'], 'price_id' => $line['price']->id], $lines);
        ['lines' => $rows] = $this->automaticTax->apply($rows, $customer, $currency);

        $rates = [];

        foreach ($rows as $i => $row) {
            $rates[$lines[$i]['price']->id] = $row['tax_rate_ids'][0] ?? null;
        }

        return $rates;
    }

    /**
     * What accepting must honor whatever changes after finalization: product names, the tax rates (manual default or
     * the automatic one per price) and whether the customer was tax exempt. Coupons are resolved by their ids and
     * their terms never change, so accepting only has to tolerate them being deleted or expired (see QuoteTerms).
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $built
     * @return array<string, mixed>
     */
    private function lockedTerms(Customer $customer, array $state, array $built): array
    {
        $prices = [];

        foreach ($built['lines'] as $line) {
            $prices[$line['price']->id] = ['name' => $line['price']->product->name, 'tax_rate' => $built['autoRates'][$line['price']->id] ?? null];
        }

        return [
            'tax_exempt' => $this->invoices->isTaxExempt($customer),
            'automatic_tax' => $state['automatic_tax'],
            'tax_rates' => $built['autoRates'] === null ? $this->invoices->defaultTaxRates(null, $customer) : [],
            'prices' => $prices,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return list<array{price: Price, quantity: ?int, amount: int, recurring: bool, inline: bool}>
     */
    private function resolveLines(array $specs): array
    {
        $lines = [];

        foreach ($specs as $spec) {
            $inline = isset($spec['price_data']) || ! empty($spec['inline']);
            $price = isset($spec['price_data'])
                ? $this->prices->create($spec['price_data'], active: false)->load('product')
                : (Price::query()->with('product')->find($spec['price']) ?? throw BillingException::noSuch("No such price: ':id'", 'line_items', replace: ['id' => $spec['price']]));

            if (! $inline) {
                $price->assertUsable();
            }

            if ($price->isMetered() && isset($spec['quantity'])) {
                throw BillingException::invalid('quantity cannot be set on metered prices.', 'line_items');
            }

            $quantity = $price->isMetered() ? null : (int) ($spec['quantity'] ?? 1);
            $lines[] = [
                'price' => $price,
                'quantity' => $quantity,
                'amount' => $quantity === null ? 0 : $price->amountForQuantity($quantity),
                'recurring' => $price->isRecurring(),
                'inline' => $inline,
            ];
        }

        if ($lines === []) {
            throw new BillingException('Missing required param: line_items.', param: 'line_items', errorCode: 'parameter_missing');
        }

        $recurring = array_column(array_filter($lines, fn (array $l) => $l['recurring']), 'price');

        if (collect($lines)->contains(fn (array $l) => $l['price']->currency !== $lines[0]['price']->currency)) {
            throw BillingException::invalid('All line items must share one currency.', 'line_items');
        }

        if (count($recurring) > self::MAX_PER_KIND || count($lines) - count($recurring) > self::MAX_PER_KIND) {
            throw BillingException::invalid('A quote may have at most 20 recurring and 20 one-time line items.', 'line_items');
        }

        if (count(array_unique(array_map(fn (Price $p) => $p->id, $recurring))) !== count($recurring)) {
            throw BillingException::invalid('A recurring price may appear only once.', 'line_items');
        }

        foreach ($recurring as $price) {
            if (! $price->sameIntervalAs($recurring[0])) {
                throw new BillingException('All recurring prices must share one billing interval.', param: 'line_items', errorCode: 'price_interval_mismatch');
            }
        }

        // Recurring lines first: the subscription's currency and interval come from the first one.
        usort($lines, fn ($a, $b) => $b['recurring'] <=> $a['recurring']);

        return $lines;
    }

    /**
     * In-memory discounts (nothing is redeemed before acceptance), validated like a checkout discount.
     *
     * @param  list<array{coupon?: string, promotion_code?: string}>  $entries
     * @return list<Discount>
     */
    private function resolveDiscounts(array $entries, Customer $customer, string $currency): array
    {
        $list = [];

        foreach ($entries as $i => $entry) {
            $source = $this->discounts->resolve($entry['coupon'] ?? null, $entry['promotion_code'] ?? null);
            $valid = $source instanceof PromotionCode ? $source->isActive() : $source->isRedeemable();

            if (! $valid) {
                throw new BillingException('This discount can no longer be redeemed.', param: 'discounts', errorCode: $source instanceof PromotionCode ? 'promotion_code_invalid' : 'coupon_expired');
            }

            if ($source instanceof PromotionCode && $source->customer_id !== null && $source->customer_id !== $customer->id) {
                throw new BillingException("Promotion code ':code' is not available for this customer.", param: 'discounts', errorCode: 'promotion_code_customer_mismatch', replace: ['code' => $source->code]);
            }

            $coupon = $source instanceof PromotionCode ? $source->coupon : $source;

            if ($coupon->amount_off !== null && strcasecmp((string) $coupon->currency, $currency) !== 0) {
                throw new BillingException("Coupon ':id' is in :couponCurrency, not :currency.", param: 'discounts', errorCode: 'coupon_currency_mismatch', replace: ['id' => $coupon->public_id, 'couponCurrency' => $coupon->currency, 'currency' => $currency]);
            }

            $list[] = (new Discount(['id' => 'di_quote_'.($i + 1), 'start' => now()]))->setRelation('coupon', $coupon);
        }

        return $list;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $built
     * @return array<string, mixed>
     */
    private function attributes(array $state, array $built): array
    {
        $full = $built['full'];

        return [
            'currency' => $built['currency'],
            'collection_method' => $state['collection_method'],
            'days_until_due' => $state['days_until_due'],
            'automatic_tax_enabled' => $state['automatic_tax'],
            'automatic_tax_status' => $built['taxStatus'],
            'discounts' => $state['discounts'] ?: null,
            'subscription_data' => $state['subscription_data'] ?: null,
            'header' => $state['header'],
            'description' => $state['description'],
            'footer' => $state['footer'],
            'metadata' => $state['metadata'] ?: null,
            'amount_subtotal' => $full['subtotal'],
            'amount_total' => $full['total'],
            'amount_discount' => $full['discount_total'],
            'amount_tax' => $full['tax'],
        ];
    }

    /**
     * @param  array<string, mixed>  $built
     */
    private function storeLines(Quote $quote, array $built): void
    {
        $ids = [];

        foreach ($built['lines'] as $i => $line) {
            $result = $built['full']['lines'][$i];
            $price = $line['price'];

            $ids[$i] = $quote->lineItems()->create([
                'price_id' => $price->id,
                'inline_price' => $line['inline'],
                'description' => $price->product->name,
                'quantity' => $line['quantity'],
                'unit_amount' => $price->unit_amount,
                'amount_subtotal' => $line['amount'],
                'amount_discount' => $result['discount_amount'],
                'amount_tax' => $result['tax_amount'],
                'amount_total' => $this->lineTotal($line['amount'], $result),
                'currency' => $built['currency'],
                'recurring' => $line['recurring'],
            ])->id;
        }

        $upfront = $built['upfront'];
        $recurring = $built['recurring'];

        $quote->update(['computed' => [
            'upfront' => $this->totals($upfront) + ['lines' => array_map(fn (array $line, int $i) => [
                'id' => $ids[$i],
                'amount_subtotal' => $line['amount'],
                'amount_discount' => $upfront['lines'][$i]['discount_amount'],
                'amount_tax' => $upfront['lines'][$i]['tax_amount'],
                'amount_total' => $this->lineTotal($line['amount'], $upfront['lines'][$i]),
                'currency' => $built['currency'],
                'description' => $line['price']->product->name,
                'price' => $line['price']->id,
                'quantity' => $line['quantity'],
            ], $built['upfrontLines'], array_keys($built['upfrontLines']))],
            'recurring' => $recurring ? $this->totals($recurring['result']) + [
                'interval' => $recurring['interval'],
                'interval_count' => $recurring['interval_count'],
            ] : null,
        ]]);
    }

    /**
     * @param  array<string, mixed>  $result  InvoiceCalculator::compute
     * @return array<string, mixed>
     */
    private function totals(array $result): array
    {
        return [
            'amount_subtotal' => $result['subtotal'],
            'amount_total' => $result['total'],
            'total_details' => ['amount_discount' => $result['discount_total'], 'amount_shipping' => 0, 'amount_tax' => $result['tax']],
        ];
    }

    /** @param  array<string, mixed>  $result */
    private function lineTotal(int $amount, array $result): int
    {
        return Amount::sum([$amount, -$result['exempt_amount'], -$result['discount_amount'], $result['tax_amount']]);
    }

    /** Null when the date has passed by the time the quote is accepted: the subscription then starts at once. */
    private function effectiveDate(array $subscriptionData): ?CarbonImmutable
    {
        $at = isset($subscriptionData['effective_date']) ? CarbonImmutable::createFromTimestampUTC((int) $subscriptionData['effective_date']) : null;

        return $at?->isFuture() ? $at : null;
    }

    private function expiry(?int $requested): CarbonImmutable
    {
        if ($requested === null) {
            return CarbonImmutable::now()->addDays(self::DEFAULT_TTL_DAYS);
        }

        $at = CarbonImmutable::createFromTimestampUTC($requested);

        if (! $at->isFuture() || $at->gt(now()->addDays(self::MAX_TTL_DAYS)->addMinute())) {
            throw BillingException::invalid('expires_at must be in the future and at most one year away.', 'expires_at');
        }

        return $at;
    }

    /** QT-<prefix>-<quote sequence>-<revision>, as Stripe. Gap-free: the counter is bumped inside the finalize transaction. */
    private function nextNumber(): string
    {
        $prefix = BillingSettings::current()->invoice_prefix
            ?? $this->context->account()->settings['invoice_prefix']
            ?? config('billing.invoice_number_prefix');

        do {
            $number = sprintf('QT-%s-%04d-1', $prefix, Sequences::next('quote'));
        } while (Quote::query()->where('number', $number)->exists());

        return $number;
    }

    /** A finalized revision keeps the chain's number with the next revision suffix (the root row is locked). */
    private function revisionNumber(Quote $root): string
    {
        $finalized = Quote::query()->where(fn ($q) => $q->whereKey($root->id)->orWhere('root_quote_id', $root->id))->whereNotNull('number')->count();

        return preg_replace('/-\d+$/', '', (string) $root->number).'-'.($finalized + 1);
    }
}
