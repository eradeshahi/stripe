<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PaymentMethodService;
use App\Billing\Services\ScheduleManager;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Billing\Support\Timestamp;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionScheduleResource;
use App\Http\Rules\Metadata;
use App\Models\Customer;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionSchedulesController extends Controller
{
    use HandlesCatalogRequests, ParsesSubscriptionInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['customer', 'subscription'];

    private const CREATE_FIELDS = ['customer', 'start_date', 'end_behavior', 'phases', 'default_settings', 'metadata', 'from_subscription'];

    private const UPDATE_FIELDS = ['phases', 'end_behavior', 'default_settings', 'metadata', 'proration_behavior'];

    public function __construct(private readonly ScheduleManager $schedules) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $query = SubscriptionSchedule::query()
            ->when($request->query('customer'), fn (Builder $q, $customer) => $q->where('customer_id', $customer));

        if ($request->query('scheduled') !== null) {
            $scheduled = filter_var($request->query('scheduled'), FILTER_VALIDATE_BOOLEAN);
            $statuses = [SubscriptionSchedule::NOT_STARTED, SubscriptionSchedule::ACTIVE];
            $scheduled ? $query->whereIn('status', $statuses) : $query->whereNotIn('status', $statuses);
        }

        foreach (['canceled_at', 'completed_at', 'released_at'] as $column) {
            $this->filterTimestamp($query, $request, $column);
        }

        return response()->json(Page::of($query, $request, SubscriptionScheduleResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, self::CREATE_FIELDS);
        $input = $this->input($request);

        if (isset($input['from_subscription'])) {
            if (array_diff(array_keys($input), ['from_subscription']) !== []) {
                throw BillingException::invalid('from_subscription cannot be combined with other parameters.', 'from_subscription');
            }

            $subscription = Subscription::query()->find((string) $input['from_subscription'])
                ?? throw BillingException::noSuch("No such subscription: ':id'", 'from_subscription', replace: ['id' => $input['from_subscription']]);

            return $this->respond($request, fn () => $this->schedules->fromSubscription($subscription));
        }

        $data = validator($input, [
            'customer' => ['required', 'string'],
            'start_date' => ['nullable', 'regex:/^(now|\d{1,11})$/'],
            'phases' => ['required', 'array', 'min:1', 'max:10'],
            ...$this->commonRules(),
        ])->validate();

        $customer = Customer::query()->find($data['customer'])
            ?? throw BillingException::noSuch("No such customer: ':id'", 'customer', replace: ['id' => $data['customer']]);

        app(PaymentMethodService::class)->assertScheduleDefaults($customer->id, $data);

        return $this->respond($request, fn () => $this->schedules->create($customer, $data));
    }

    public function show(Request $request, SubscriptionSchedule $subscriptionSchedule): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return SubscriptionScheduleResource::make($subscriptionSchedule)->response()->setStatusCode(200);
    }

    public function update(Request $request, SubscriptionSchedule $subscriptionSchedule): JsonResponse
    {
        $this->rejectUnknown($request, self::UPDATE_FIELDS);

        $data = validator($this->input($request), [
            'phases' => ['nullable', 'array', 'min:1', 'max:10'],
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
            ...$this->commonRules(),
        ])->validate();

        $stored = [$subscriptionSchedule->default_settings['default_payment_method'] ?? null, ...$subscriptionSchedule->phases->pluck('default_payment_method')];
        app(PaymentMethodService::class)->assertScheduleDefaults($subscriptionSchedule->customer_id, $data, array_values(array_filter($stored)));

        return $this->respond($request, fn () => $this->schedules->update($subscriptionSchedule, $data));
    }

    public function release(Request $request, SubscriptionSchedule $subscriptionSchedule): JsonResponse
    {
        $this->rejectUnknown($request, ['preserve_cancel_date']);

        $preserve = $this->flag($request, 'preserve_cancel_date', false);

        return $this->respond($request, fn () => $this->schedules->release($subscriptionSchedule, $preserve));
    }

    public function cancel(Request $request, SubscriptionSchedule $subscriptionSchedule): JsonResponse
    {
        $this->rejectUnknown($request, ['invoice_now', 'prorate']);

        $invoiceNow = $this->flag($request, 'invoice_now', true);
        $prorate = $this->flag($request, 'prorate', true);

        return $this->respond($request, fn () => $this->schedules->cancel($subscriptionSchedule, $invoiceNow, $prorate));
    }

    /** @param  callable(): SubscriptionSchedule  $mutation */
    private function respond(Request $request, callable $mutation): JsonResponse
    {
        $schedule = $this->mutate($request, self::EXPANDABLE, $mutation);

        return SubscriptionScheduleResource::make($schedule->refresh())->response()->setStatusCode(200);
    }

    private function flag(Request $request, string $name, bool $default): bool
    {
        $value = $request->input($name);

        return $value === null || $value === '' ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** @return array<string, mixed> */
    private function commonRules(): array
    {
        $discount = fn (string $prefix) => [
            $prefix => ['nullable', 'array', 'max:20'],
            "{$prefix}.*" => ['array'],
            "{$prefix}.*.coupon" => ['nullable', 'string'],
            "{$prefix}.*.promotion_code" => ['nullable', 'string'],
            "{$prefix}.*.discount" => ['nullable', 'string'],
        ];

        return [
            'end_behavior' => ['nullable', Rule::in(['release', 'cancel'])],
            'metadata' => ['nullable', new Metadata],
            'default_settings' => ['nullable', 'array'],
            'default_settings.billing_cycle_anchor' => ['nullable', Rule::in(['automatic', 'phase_start'])],
            'default_settings.collection_method' => ['nullable', Rule::in(['charge_automatically', 'send_invoice'])],
            'default_settings.default_payment_method' => ['nullable', 'string', 'max:255'],
            'default_settings.description' => ['nullable', 'string', 'max:500'],
            'default_settings.invoice_settings.days_until_due' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'phases.*' => ['array'],
            'phases.*.currency' => ['nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'phases.*.start_date' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'phases.*.end_date' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'phases.*.iterations' => ['nullable', 'integer', 'min:1'],
            'phases.*.duration' => ['nullable', 'array'],
            'phases.*.duration.interval' => ['required_with:phases.*.duration', Rule::in(['day', 'week', 'month', 'year'])],
            'phases.*.duration.interval_count' => ['nullable', 'integer', 'min:1'],
            'phases.*.items' => ['required', 'array', 'min:1', 'max:20'],
            'phases.*.items.*.price' => ['required', 'string'],
            'phases.*.items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'phases.*.items.*.metadata' => ['nullable', new Metadata],
            'phases.*.items.*.tax_rates' => ['nullable', 'array', 'max:5'],
            'phases.*.items.*.tax_rates.*' => ['string'],
            ...$discount('phases.*.items.*.discounts'),
            ...$discount('phases.*.discounts'),
            'phases.*.add_invoice_items' => ['nullable', 'array', 'max:20'],
            'phases.*.add_invoice_items.*.price' => ['required', 'string'],
            'phases.*.add_invoice_items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'phases.*.billing_cycle_anchor' => ['nullable', Rule::in(['automatic', 'phase_start'])],
            'phases.*.collection_method' => ['nullable', Rule::in(['charge_automatically', 'send_invoice'])],
            'phases.*.default_payment_method' => ['nullable', 'string', 'max:255'],
            'phases.*.default_tax_rates' => ['nullable', 'array', 'max:5'],
            'phases.*.default_tax_rates.*' => ['string'],
            'phases.*.description' => ['nullable', 'string', 'max:500'],
            'phases.*.invoice_settings.days_until_due' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'phases.*.metadata' => ['nullable', new Metadata],
            'phases.*.proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
            'phases.*.trial_end' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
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
