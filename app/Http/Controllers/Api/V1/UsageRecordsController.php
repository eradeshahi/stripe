<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\SubscriptionService;
use App\Http\Controllers\Controller;
use App\Http\Resources\UsageRecordResource;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Legacy usage reporting for metered prices without a meter. */
class UsageRecordsController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function store(Request $request, SubscriptionItem $subscriptionItem): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
            'timestamp' => ['nullable', 'regex:/^(now|\d+)$/'],
            'action' => ['nullable', 'in:increment,set'],
        ]);

        if ($subscriptionItem->price->meter_id) {
            throw BillingException::invalid('This item is billed from a meter; send billing/meter_events instead.');
        }

        $timestamp = isset($data['timestamp']) && $data['timestamp'] !== 'now'
            ? CarbonImmutable::createFromTimestampUTC((int) $data['timestamp'])
            : null;

        $record = $this->subscriptions->recordUsage(
            $subscriptionItem,
            (int) $data['quantity'],
            $timestamp,
            $data['action'] ?? 'increment',
            $request->header('Idempotency-Key'),
        );

        return (new UsageRecordResource($record))->response()->setStatusCode(200);
    }
}
