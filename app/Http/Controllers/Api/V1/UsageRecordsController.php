<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\SubscriptionService;
use App\Billing\Services\UsageAggregator;
use App\Http\Controllers\Controller;
use App\Http\Resources\UsageRecordResource;
use App\Models\InvoiceLineItem;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Legacy usage reporting for metered prices without a meter. */
class UsageRecordsController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly UsageAggregator $usage,
    ) {}

    public function store(Request $request, SubscriptionItem $subscriptionItem): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:999999999'],
            'timestamp' => ['nullable', 'regex:/^(now|\d{1,11})$/'],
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

    /** Newest first: the open period (invoice null), then one row per invoiced usage period. */
    public function summaries(Request $request, SubscriptionItem $subscriptionItem): JsonResponse
    {
        $item = $subscriptionItem->loadMissing('price', 'subscription');

        if (! $item->price->isMetered()) {
            throw BillingException::invalid('Usage summaries exist only for metered subscription items.');
        }

        $rows = [];
        $subscription = $item->subscription;

        if (in_array($subscription->status, SubscriptionStatus::billable(), true)) {
            $rows[] = $this->summary($item, 'open'.$subscription->current_period_start->getTimestamp(), null,
                $subscription->current_period_start, $subscription->current_period_end);
        }

        $lines = InvoiceLineItem::query()
            ->with('invoice:id,status')
            ->where('subscription_item_id', $item->id)
            ->where('proration', false)
            ->whereNotNull('period_start')
            ->whereNotNull('period_end')
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Void->value))
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->get();

        foreach ($lines as $line) {
            $rows[] = $this->summary($item, $line->id, $line->invoice_id, $line->period_start, $line->period_end);
        }

        $limit = $request->query('limit', 10);

        if (! is_numeric($limit) || (int) $limit != $limit || $limit < 1 || $limit > 100) {
            throw BillingException::invalid('Invalid limit: it must be an integer between 1 and 100.', 'limit');
        }

        $limit = (int) $limit;
        $ids = array_column($rows, 'id');
        $after = $request->query('starting_after');
        $before = $request->query('ending_before');

        if ($after !== null && $before !== null) {
            throw BillingException::invalid('You may pass only one of starting_after and ending_before.', 'starting_after');
        }

        foreach (['starting_after' => $after, 'ending_before' => $before] as $name => $cursor) {
            if ($cursor !== null && (! is_string($cursor) || ! in_array($cursor, $ids, true))) {
                throw BillingException::invalid('Invalid :name.', $name, replace: ['name' => $name]);
            }
        }

        if ($after !== null) {
            $rows = array_slice($rows, array_search($after, $ids, true) + 1);
        }

        if ($before !== null) {
            $rows = array_slice($rows, 0, array_search($before, $ids, true));
        }

        $hasMore = count($rows) > $limit;
        $rows = $before !== null ? array_slice($rows, -$limit) : array_slice($rows, 0, $limit);

        return response()->json([
            'object' => 'list',
            'data' => $rows,
            'has_more' => $hasMore,
            'url' => "/v1/subscription_items/{$item->id}/usage_record_summaries",
        ]);
    }

    /** @return array<string, mixed> */
    private function summary(SubscriptionItem $item, string $seed, ?string $invoiceId, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return [
            'id' => 'sis_'.substr(hash('sha256', $item->id.'|'.$seed), 0, 24),
            'object' => 'usage_record_summary',
            'invoice' => $invoiceId,
            'livemode' => (bool) $item->livemode,
            'period' => ['start' => $start->getTimestamp(), 'end' => $invoiceId === null ? null : $end->getTimestamp()],
            'subscription_item' => $item->id,
            'total_usage' => $this->usage->quantityFor($item, $start, $end),
        ];
    }
}
