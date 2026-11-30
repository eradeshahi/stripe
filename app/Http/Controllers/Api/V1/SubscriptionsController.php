<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PaymentMethodService;
use App\Billing\Services\SubscriptionService;
use App\Billing\Support\Amount;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Billing\Support\SubscriptionSearch;
use App\Billing\Support\Timestamp;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Customer;
use App\Models\DunningPolicy;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionsController extends Controller
{
    use HandlesCatalogRequests, ParsesSubscriptionInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['customer', 'latest_invoice', 'discounts', 'items.data.price.product'];

    private const FEEDBACK = ['customer_service', 'low_quality', 'missing_features', 'other', 'switched_service', 'too_complex', 'too_expensive', 'unused'];

    private const CREATE_FIELDS = [
        'customer', 'items', 'collection_method', 'days_until_due', 'payment_behavior', 'proration_behavior', 'billing_cycle_anchor', 'billing_cycle_anchor_config',
        'backdate_start_date', 'cancel_at', 'cancel_at_period_end', 'trial_end', 'trial_period_days', 'trial_settings',
        'default_payment_method', 'default_tax_rates', 'description', 'coupon', 'promotion_code', 'discounts', 'add_invoice_items',
        'pause_collection', 'billing_thresholds', 'metadata', 'currency', 'automatic_tax', 'dunning_policy',
    ];

    private const UPDATE_FIELDS = [
        'items', 'collection_method', 'days_until_due', 'payment_behavior', 'proration_behavior', 'proration_date', 'billing_cycle_anchor',
        'cancel_at', 'cancel_at_period_end', 'cancellation_details', 'trial_end', 'trial_settings', 'default_payment_method',
        'default_tax_rates', 'description', 'coupon', 'promotion_code', 'discounts', 'add_invoice_items', 'pause_collection', 'billing_thresholds', 'metadata',
        'automatic_tax', 'dunning_policy',
    ];

    private const IGNORED = ['off_session', 'payment_settings', 'expand'];

    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $status = $request->query('status');
        $valid = [...array_map(fn (SubscriptionStatus $s) => $s->value, SubscriptionStatus::cases()), 'all', 'ended'];

        if ($status !== null && ! in_array($status, $valid, true)) {
            throw BillingException::invalid('Invalid status filter.', 'status');
        }

        $ended = [SubscriptionStatus::Canceled->value, SubscriptionStatus::IncompleteExpired->value];

        $query = Subscription::query()
            ->with(['items.price', 'discounts.coupon', 'customer'])
            ->when(Expand::has($request, 'latest_invoice'), fn (Builder $q) => $q->with('latestInvoice.lines'))
            ->when($request->query('customer'), fn (Builder $q, $customer) => $q->where('customer_id', $customer))
            ->when($request->query('price'), fn (Builder $q, $price) => $q->whereHas('items', fn ($i) => $i->where('price_id', $price)))
            ->when($request->query('collection_method'), fn (Builder $q, $method) => $q->where('collection_method', $method))
            ->when(
                $status,
                fn (Builder $q) => match ($status) {
                    'all' => $q,
                    'ended' => $q->whereIn('status', $ended),
                    default => $q->where('status', $status),
                },
                fn (Builder $q) => $q->whereNotIn('status', $ended),
            );

        $this->filterTimestamp($query, $request, 'current_period_start');
        $this->filterTimestamp($query, $request, 'current_period_end');

        return response()->json(Page::of($query, $request, SubscriptionResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, self::CREATE_FIELDS, self::IGNORED);
        $input = $this->input($request);

        $data = validator($input, $this->createRules($input))->validate();
        $customer = Customer::query()->find($data['customer']) ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $data['customer']]);
        app(PaymentMethodService::class)->assertAttached($data['default_payment_method'] ?? null, $customer->id, 'default_payment_method');

        $options = collect($data)->except(['customer', 'items'])->all();
        $options['metadata'] = Metadata::normalize($data['metadata'] ?? null);

        return $this->respond($request, fn () => $this->subscriptions->create($customer, $data['items'], $options));
    }

    public function show(Request $request, Subscription $subscription): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return SubscriptionResource::make($subscription)->response()->setStatusCode(200);
    }

    public function update(Request $request, Subscription $subscription): JsonResponse
    {
        $this->rejectUnknown($request, self::UPDATE_FIELDS, [...self::IGNORED, 'currency']);

        $data = validator($this->input($request), $this->updateRules())->validate();

        if ($subscription->schedule_id && array_diff(array_keys($data), ['metadata', 'description', 'expand'])) {
            throw new BillingException('The subscription is managed by the subscription schedule :id; update the schedule instead.', errorCode: 'subscription_managed_by_schedule', replace: ['id' => $subscription->schedule_id]);
        }

        // Checked here, not in the service: schedule phase changes keep applying an id detached in the meantime.
        if (($data['default_payment_method'] ?? null) !== $subscription->default_payment_method) {
            app(PaymentMethodService::class)->assertAttached($data['default_payment_method'] ?? null, $subscription->customer_id, 'default_payment_method');
        }

        return $this->respond($request, fn () => $this->subscriptions->update($subscription, $data));
    }

    public function destroy(Request $request, Subscription $subscription): JsonResponse
    {
        $this->rejectUnknown($request, ['invoice_now', 'prorate', 'cancellation_details'], ['expand']);

        $data = validator($this->input($request), [
            'invoice_now' => ['nullable', 'boolean'],
            'prorate' => ['nullable', 'boolean'],
            'cancellation_details' => ['nullable', 'array'],
            'cancellation_details.comment' => ['nullable', 'string', 'max:5000'],
            'cancellation_details.feedback' => ['nullable', Rule::in(self::FEEDBACK)],
        ])->validate();

        return $this->respond($request, fn () => $this->subscriptions->cancel(
            $subscription,
            invoiceNow: (bool) ($data['invoice_now'] ?? false),
            prorate: (bool) ($data['prorate'] ?? false),
            details: $data['cancellation_details'] ?? null,
        ));
    }

    public function resume(Request $request, Subscription $subscription): JsonResponse
    {
        $this->rejectUnknown($request, ['billing_cycle_anchor', 'proration_behavior'], ['expand', 'proration_date']);

        $data = validator($this->input($request), [
            'billing_cycle_anchor' => ['nullable', Rule::in(['now', 'unchanged'])],
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
        ])->validate();

        return $this->respond($request, fn () => $this->subscriptions->resume($subscription, array_filter($data)));
    }

    public function pause(Request $request, Subscription $subscription): JsonResponse
    {
        $this->rejectUnknown($request, ['proration_behavior', 'resumes_at'], ['expand']);

        $data = validator($this->input($request), [
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none'])],
            'resumes_at' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
        ])->validate();

        if ($subscription->schedule_id) {
            throw new BillingException('The subscription is managed by the subscription schedule :id; update the schedule instead.', errorCode: 'subscription_managed_by_schedule', replace: ['id' => $subscription->schedule_id]);
        }

        return $this->respond($request, fn () => $this->subscriptions->pause($subscription, array_filter($data, fn ($v) => $v !== null)));
    }

    public function search(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        return response()->json(SubscriptionSearch::result(Subscription::query()->with(['items.price', 'discounts.coupon']), $request, SubscriptionResource::class));
    }

    /** @param  callable(): Subscription  $mutation */
    private function respond(Request $request, callable $mutation): JsonResponse
    {
        $subscription = $this->mutate($request, self::EXPANDABLE, $mutation);

        return SubscriptionResource::make($subscription)->response()->setStatusCode(200);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function createRules(array $input): array
    {
        return [
            'customer' => ['required', 'string'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*' => ['array'],
            'collection_method' => ['nullable', Rule::in(['charge_automatically', 'send_invoice'])],
            'days_until_due' => [($input['collection_method'] ?? null) === 'send_invoice' ? 'required' : 'nullable', 'integer', 'min:1', 'max:3650'],
            'payment_behavior' => ['nullable', 'string', 'max:40'],
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
            'billing_cycle_anchor' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'backdate_start_date' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'billing_cycle_anchor_config' => ['nullable', 'array'],
            'billing_cycle_anchor_config.day_of_month' => ['required_with:billing_cycle_anchor_config', 'integer', 'between:1,31'],
            'billing_cycle_anchor_config.month' => ['nullable', 'integer', 'between:1,12'],
            'billing_cycle_anchor_config.hour' => ['nullable', 'integer', 'between:0,23'],
            'billing_cycle_anchor_config.minute' => ['nullable', 'integer', 'between:0,59'],
            'billing_cycle_anchor_config.second' => ['nullable', 'integer', 'between:0,59'],
            'cancel_at' => ['nullable', 'regex:/^(\d{1,11}|min_period_end|max_period_end|max_billed_until)$/'],
            'cancel_at_period_end' => ['nullable', 'boolean'],
            'trial_end' => ['nullable', 'regex:/^(now|\d{1,11})$/'],
            'trial_period_days' => ['nullable', 'integer'],
            'currency' => ['nullable', 'string', 'alpha', 'size:3'],
            ...$this->sharedRules(),
            ...$this->itemRules(),
        ];
    }

    /** @return array<string, mixed> */
    private function updateRules(): array
    {
        return [
            'items' => ['nullable', 'array', 'max:20'],
            'items.*' => ['array'],
            'items.*.id' => ['nullable', 'string'],
            'items.*.deleted' => ['nullable', 'boolean'],
            'items.*.clear_usage' => ['nullable', 'boolean'],
            'collection_method' => ['nullable', Rule::in(['charge_automatically', 'send_invoice'])],
            'days_until_due' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'payment_behavior' => ['nullable', 'string', 'max:40'],
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
            'proration_date' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'billing_cycle_anchor' => ['nullable', Rule::in(['now', 'unchanged'])],
            'cancel_at' => ['nullable', 'regex:/^(\d{1,11}|min_period_end|max_period_end|max_billed_until)$/'],
            'cancel_at_period_end' => ['nullable', 'boolean'],
            'cancellation_details' => ['nullable', 'array'],
            'cancellation_details.comment' => ['nullable', 'string', 'max:5000'],
            'cancellation_details.feedback' => ['nullable', Rule::in(self::FEEDBACK)],
            'trial_end' => ['nullable', 'regex:/^(now|\d{1,11})$/'],
            ...$this->sharedRules(),
            ...$this->itemRules(),
        ];
    }

    /** @return array<string, mixed> */
    private function sharedRules(): array
    {
        return [
            'description' => ['nullable', 'string', 'max:500'],
            'dunning_policy' => ['nullable', 'string', new TenantExists(DunningPolicy::class)],
            'default_payment_method' => ['nullable', 'string', 'max:255'],
            'default_tax_rates' => ['nullable', 'array', 'max:5'],
            'default_tax_rates.*' => ['string'],
            'coupon' => ['nullable', 'string'],
            'promotion_code' => ['nullable', 'string'],
            'discounts' => ['nullable', 'array', 'max:20'],
            'discounts.*.coupon' => ['nullable', 'string'],
            'discounts.*.promotion_code' => ['nullable', 'string'],
            'discounts.*.discount' => ['nullable', 'string'],
            'add_invoice_items' => ['nullable', 'array', 'max:20'],
            'add_invoice_items.*.price' => ['required', 'string'],
            'add_invoice_items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'pause_collection' => ['nullable', 'array'],
            'pause_collection.behavior' => ['nullable', Rule::in(['keep_as_draft', 'mark_uncollectible', 'void'])],
            'pause_collection.resumes_at' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'billing_thresholds' => ['nullable', 'array'],
            'billing_thresholds.amount_gte' => ['required_with:billing_thresholds', 'integer', 'min:1', 'max:'.Amount::MAX],
            'billing_thresholds.reset_billing_cycle_anchor' => ['nullable', 'boolean'],
            'trial_settings' => ['nullable', 'array'],
            'trial_settings.end_behavior' => ['nullable', 'array'],
            'trial_settings.end_behavior.missing_payment_method' => ['nullable', Rule::in(['create_invoice', 'cancel', 'pause'])],
            'trial_settings.end_behavior.billing_cycle_anchor' => ['nullable', Rule::in(['now', 'unchanged'])],
            'metadata' => ['nullable', new Metadata],
            'automatic_tax' => ['nullable', 'array'],
            'automatic_tax.enabled' => ['required_with:automatic_tax', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function itemRules(): array
    {
        return [
            'items.*.price' => ['nullable', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'items.*.tax_rates' => ['nullable', 'array', 'max:5'],
            'items.*.tax_rates.*' => ['string'],
            'items.*.metadata' => ['nullable', new Metadata],
            'items.*.discounts' => ['nullable', 'array', 'max:20'],
            'items.*.discounts.*.coupon' => ['nullable', 'string'],
            'items.*.discounts.*.promotion_code' => ['nullable', 'string'],
            'items.*.discounts.*.discount' => ['nullable', 'string'],
        ];
    }

    /** `{gt,gte,lt,lte}` or a bare timestamp (>=) on a timestamp column. */
    private function filterTimestamp(Builder $query, Request $request, string $column): void
    {
        $filter = $request->query($column);

        if ($filter === null) {
            return;
        }

        $operators = ['gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

        foreach (is_array($filter) ? $filter : ['gte' => $filter] as $op => $timestamp) {
            if (! isset($operators[$op]) || ! Timestamp::isValid($timestamp)) {
                throw BillingException::invalid('Invalid :column filter.', $column, replace: ['column' => $column]);
            }

            $query->where($column, $operators[$op], CarbonImmutable::createFromTimestampUTC((int) $timestamp));
        }
    }
}
