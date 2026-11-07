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

        // Usage up to usage_from was settled elsewhere (a replaced item, a threshold invoice).
        $start = $item->usage_from && $item->usage_from->greaterThan($start) ? $item->usage_from : $start;

        if (! $price->meter_id) {
            return $this->legacyQuantity($item, $start, $end);
        }

        $meter = BillingMeter::query()->find($price->meter_id);

        // Usage is not bound to a subscription, so a customer's events bill on their earliest item only.
        if (! $meter || $this->hasEarlierItemOnMeter($item, $price->meter_id)) {
            return 0;
        }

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

    /**
     * Legacy usage records by the price's aggregate_usage. The usage at one timestamp is its "increment" records added
     * up, a "set" replacing what came before; sum adds those up, max takes the largest, last_during_period the latest in
     * the period and last_ever the latest before its end, from any earlier period (as in Stripe).
     */
    public function legacyQuantity(SubscriptionItem $item, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $mode = $item->price->aggregate_usage ?? 'sum';
        $records = $item->usageRecords()->where('timestamp', '<', $end);

        // Usage before usage_from was settled elsewhere, so last_ever looks back no further.
        $from = $mode === 'last_ever' ? $item->usage_from : $start;
        $from && $records->where('timestamp', '>=', $from);

        if (in_array($mode, ['last_during_period', 'last_ever'], true)) {
            $latest = (clone $records)->max('timestamp');

            if ($latest === null) {
                return 0;
            }

            $records->where('timestamp', $latest);
        }

        $byTimestamp = [];

        foreach ($records->orderBy('timestamp')->orderBy('id')->get(['quantity', 'action', 'timestamp']) as $record) {
            $at = $record->timestamp->getTimestamp();
            $byTimestamp[$at] = $record->action === 'set' ? $record->quantity : ($byTimestamp[$at] ?? 0) + $record->quantity;
        }

        return match ($mode) {
            'max' => $byTimestamp === [] ? 0 : max($byTimestamp),
            'last_during_period', 'last_ever' => (int) end($byTimestamp),
            default => array_sum($byTimestamp),
        };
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
