<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\SubscriptionService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionItemResource;
use App\Http\Rules\Metadata;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Thin wrappers over SubscriptionService::update() so proration and event rules live in one place. */
class SubscriptionItemsController extends Controller
{
    use HandlesCatalogRequests, ParsesSubscriptionInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['price.product'];

    private const CONTROL = ['proration_behavior', 'proration_date', 'payment_behavior'];

    private const ENTRY = ['price', 'quantity', 'metadata', 'tax_rates'];

    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $subscription = $this->subscription((string) Page::filter($request, 'subscription'));
        $query = SubscriptionItem::query()->with('price')->where('subscription_id', $subscription->id);

        return response()->json(Page::of($query, $request, SubscriptionItemResource::class));
    }

    public function show(Request $request, SubscriptionItem $subscriptionItem): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->item($subscriptionItem);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['subscription', ...self::ENTRY, ...self::CONTROL], ['expand', 'billing_thresholds']);

        $data = validator($this->input($request), [
            'subscription' => ['required', 'string'],
            'price' => ['required', 'string'],
            ...$this->rules(),
        ])->validate();

        $subscription = $this->subscription($data['subscription']);
        $entry = array_intersect_key($data, array_flip(self::ENTRY));

        $updated = $this->mutate($request, self::EXPANDABLE, fn () => $this->subscriptions->update($subscription, $this->control($data) + ['items' => [$entry]]));

        return $this->item($updated->items()->where('price_id', $data['price'])->firstOrFail());
    }

    public function update(Request $request, SubscriptionItem $subscriptionItem): JsonResponse
    {
        $this->rejectUnknown($request, [...self::ENTRY, ...self::CONTROL], ['expand', 'billing_thresholds']);

        $data = validator($this->input($request), ['price' => ['nullable', 'string'], ...$this->rules()])->validate();
        $entry = ['id' => $subscriptionItem->id] + array_intersect_key($data, array_flip(self::ENTRY));

        $this->mutate($request, self::EXPANDABLE, fn () => $this->subscriptions->update($subscriptionItem->subscription, $this->control($data) + ['items' => [$entry]]));

        return $this->item($subscriptionItem->fresh());
    }

    public function destroy(Request $request, SubscriptionItem $subscriptionItem): JsonResponse
    {
        $this->rejectUnknown($request, ['clear_usage', 'proration_behavior', 'proration_date'], ['expand']);

        $data = validator($this->input($request), [
            'clear_usage' => ['nullable', 'boolean'],
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
            'proration_date' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
        ])->validate();

        $entry = ['id' => $subscriptionItem->id, 'deleted' => true, 'clear_usage' => (bool) ($data['clear_usage'] ?? false)];

        $this->mutate($request, self::EXPANDABLE, fn () => $this->subscriptions->update($subscriptionItem->subscription, $this->control($data) + ['items' => [$entry]]));

        return response()->json(['id' => $subscriptionItem->id, 'object' => 'subscription_item', 'deleted' => true]);
    }

    private function item(SubscriptionItem $item): JsonResponse
    {
        return SubscriptionItemResource::make($item)->response()->setStatusCode(200);
    }

    private function subscription(string $id): Subscription
    {
        if ($id === '') {
            throw new BillingException('Missing required param: subscription.', param: 'subscription', errorCode: 'parameter_missing');
        }

        return Subscription::query()->find($id) ?? throw BillingException::noSuch("No such subscription: ':id'", 'subscription', replace: ['id' => $id]);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'quantity' => ['nullable', 'integer', 'min:0', 'max:999999999'],
            'metadata' => ['nullable', new Metadata],
            'tax_rates' => ['nullable', 'array', 'max:5'],
            'tax_rates.*' => ['string'],
            'proration_behavior' => ['nullable', Rule::in(['create_prorations', 'none', 'always_invoice'])],
            'proration_date' => ['nullable', 'integer', 'min:1', 'max:99999999999'],
            'payment_behavior' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function control(array $data): array
    {
        return array_filter(array_intersect_key($data, array_flip(self::CONTROL)), fn ($v) => $v !== null);
    }
}
