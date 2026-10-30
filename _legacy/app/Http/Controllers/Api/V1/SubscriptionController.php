<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\SubscriptionPauseRequest;
use App\Http\Requests\SubscriptionResumeRequest;
use App\Http\Requests\SubscriptionStoreRequest;
use App\Http\Requests\SubscriptionUpdateRequest;
use App\Http\Requests\SubscriptionUsageRequest;
use App\Jobs\RecordUsageJob;
use App\Repositories\Contracts\SubscriptionRepositoryInterface;
use App\Services\Billing\SubscriptionService;
use App\Support\DTOs\SubscriptionData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Response;

final class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService,
        private readonly SubscriptionRepositoryInterface $subscriptions,
    ) {
    }

    public function store(SubscriptionStoreRequest $request): JsonResponse
    {
        $subscription = $this->subscriptionService->create(new SubscriptionData($request->validated()));

        return response()->json($subscription->load(['plan', 'items']), Response::HTTP_CREATED);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'customer_id', 'plan_id']);
        $paginated = $this->subscriptions->paginate($filters, (int) $request->input('per_page', 15));

        return response()->json($paginated);
    }

    public function show(string $subscriptionId): JsonResponse
    {
        $subscription = $this->subscriptions->findById($subscriptionId);

        abort_if(! $subscription, Response::HTTP_NOT_FOUND, 'Subscription not found');

        return response()->json($subscription->load(['plan', 'customer', 'items', 'invoices']));
    }

    public function update(SubscriptionUpdateRequest $request, string $subscriptionId): JsonResponse
    {
        $subscription = $this->subscriptions->findById($subscriptionId);

        abort_if(! $subscription, Response::HTTP_NOT_FOUND, 'Subscription not found');

        $updated = $this->subscriptionService->update($subscription, new SubscriptionData($request->validated()));

        return response()->json($updated->load(['plan', 'items']));
    }

    public function pause(SubscriptionPauseRequest $request, string $subscriptionId): JsonResponse
    {
        $subscription = $this->subscriptions->findById($subscriptionId);
        abort_if(! $subscription, Response::HTTP_NOT_FOUND, 'Subscription not found');

        $paused = $this->subscriptionService->pause($subscription);

        return response()->json($paused);
    }

    public function resume(SubscriptionResumeRequest $request, string $subscriptionId): JsonResponse
    {
        $subscription = $this->subscriptions->findById($subscriptionId);
        abort_if(! $subscription, Response::HTTP_NOT_FOUND, 'Subscription not found');

        $resumed = $this->subscriptionService->resume($subscription);

        return response()->json($resumed);
    }

    public function cancel(Request $request, string $subscriptionId): JsonResponse
    {
        $subscription = $this->subscriptions->findById($subscriptionId);
        abort_if(! $subscription, Response::HTTP_NOT_FOUND, 'Subscription not found');

        $cancelAtPeriodEnd = $request->boolean('cancel_at_period_end', false);

        $canceled = $this->subscriptionService->cancel($subscription, $cancelAtPeriodEnd);

        return response()->json($canceled);
    }

    public function recordUsage(SubscriptionUsageRequest $request, string $subscriptionId): JsonResponse
    {
        RecordUsageJob::dispatch(
            $request->validated('subscription_item_id'),
            [
                'quantity' => $request->validated('quantity'),
                'unit_amount_cents' => $request->validated('unit_amount_cents'),
                'period_start' => $request->validated('period_start'),
                'period_end' => $request->validated('period_end'),
                'metadata' => $request->validated('metadata', []),
                'recorded_at' => now(),
            ],
        );

        return response()->json(['message' => 'Usage recorded'], Response::HTTP_ACCEPTED);
    }
}

