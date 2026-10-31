<?php

namespace App\Billing\Services;

use App\Billing\Enums\SubscriptionStatus;
use App\Models\BillingMeter;
use App\Models\MeterEvent;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;

/**
 * Turns reported usage into the quantity billed for a metered subscription item. Meter-backed prices read
 * meter events; prices without a meter fall back to legacy usage records.
 */
class UsageAggregator
{
    private const SCALE = 8;

    public function quantityFor(SubscriptionItem $item, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $price = $item->price;

        if (! $price->meter_id) {
            return $this->legacyQuantity($item, $start, $end);
        }

        $meter = BillingMeter::query()->find($price->meter_id);

        // Usage is not bound to a subscription, so a customer's events bill on their earliest item only.
        if (! $meter || $this->hasEarlierItemOnMeter($item, $price->meter_id)) {
            return 0;
        }

        // A replacement item must not bill what the removed item on the same meter already settled.
        $start = $item->usage_from && $item->usage_from->greaterThan($start) ? $item->usage_from : $start;

        $total = $this->aggregate($meter, $item->subscription->customer_id, $start, $end);

        // The invoice clamps the cycle total, never individual events.
        return bccomp($total, '0', self::SCALE) <= 0 ? 0 : (int) bcadd(bcadd($total, '0.5', self::SCALE), '0', 0);
    }

    /** Raw aggregate for [$start, $end) as a decimal string; may be negative for sum meters. */
    public function aggregate(BillingMeter $meter, string $customerId, CarbonImmutable $start, CarbonImmutable $end): string
    {
        $events = MeterEvent::query()
            ->where('billing_meter_id', $meter->id)
            ->where('customer_id', $customerId)
            ->whereNull('cancelled_at')
            ->where('timestamp', '>=', $start)
            ->where('timestamp', '<', $end);

        return match ($meter->aggregation) {
            'count' => (string) $events->count(),
            'last' => $this->decimal($events->orderByDesc('timestamp')->orderByDesc('id')->value('value') ?? 0),
            default => $this->decimal($events->sum('value')),
        };
    }

    /**
     * Aggregate per fixed-size window over [$from, $to) (unix seconds).
     *
     * @return array<int, string> window index => decimal string; empty windows are absent
     */
    public function buckets(BillingMeter $meter, string $customerId, int $from, int $to, int $window): array
    {
        $buckets = [];

        $events = MeterEvent::query()
            ->where('billing_meter_id', $meter->id)
            ->where('customer_id', $customerId)
            ->whereNull('cancelled_at')
            ->where('timestamp', '>=', CarbonImmutable::createFromTimestampUTC($from))
            ->where('timestamp', '<', CarbonImmutable::createFromTimestampUTC($to))
            ->orderBy('timestamp')
            ->orderBy('id')
            ->select(['id', 'timestamp', 'value']);

        foreach ($events->cursor() as $event) {
            $index = intdiv($event->timestamp->getTimestamp() - $from, $window);
            $value = $this->decimal($event->value);

            $buckets[$index] = match ($meter->aggregation) {
                'count' => (string) ((int) ($buckets[$index] ?? 0) + 1),
                'last' => $value,
                default => bcadd($buckets[$index] ?? '0', $value, self::SCALE),
            };
        }

        return $buckets;
    }

    /** Legacy usage records (sum): "increment" adds up, "set" overwrites only the usage at its own timestamp. */
    public function legacyQuantity(SubscriptionItem $item, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $byTimestamp = [];

        $records = $item->usageRecords()
            ->where('timestamp', '>=', $start)
            ->where('timestamp', '<', $end)
            ->orderBy('timestamp')
            ->orderBy('id')
            ->get(['quantity', 'action', 'timestamp']);

        foreach ($records as $record) {
            $at = $record->timestamp->getTimestamp();
            $byTimestamp[$at] = $record->action === 'set' ? $record->quantity : ($byTimestamp[$at] ?? 0) + $record->quantity;
        }

        return array_sum($byTimestamp);
    }

    public function decimal(mixed $value): string
    {
        return is_string($value) && is_numeric($value) && ! str_contains(strtolower($value), 'e')
            ? bcadd($value, '0', self::SCALE)
            : number_format((float) $value, self::SCALE, '.', '');
    }

    private function hasEarlierItemOnMeter(SubscriptionItem $item, string $meterId): bool
    {
        $statuses = array_map(fn (SubscriptionStatus $status) => $status->value, SubscriptionStatus::billable());

        // Start from the customer's subscriptions: the planner otherwise walks every item that shares the meter's price.
        $subscriptionIds = Subscription::query()
            ->where('customer_id', $item->subscription->customer_id)
            ->whereIn('status', $statuses)
            ->pluck('id');

        return $subscriptionIds->isNotEmpty() && SubscriptionItem::query()
            ->where('id', '!=', $item->id)
            ->whereIn('subscription_id', $subscriptionIds)
            ->whereHas('price', fn ($q) => $q->where('meter_id', $meterId))
            ->where(fn ($q) => $q
                ->where('created_at', '<', $item->created_at)
                ->orWhere(fn ($q) => $q->where('created_at', $item->created_at)->where('id', '<', $item->id)))
            ->exists();
    }
}
