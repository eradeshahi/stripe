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
        return $this->explain($item, $start, $end)['quantity'];
    }

    /**
     * The billed quantity with where it came from, stored on usage lines so an invoice can be explained later:
     * the events counted are those in [start, end) received by computed_at and not cancelled at that time.
     *
     * @return array{source: string, meter: ?string, aggregation: string, start: int, end: int, events: int, value: string, quantity: int, billed_on_item: ?string, computed_at: int}
     */
    public function explain(SubscriptionItem $item, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $price = $item->price;

        // Usage up to usage_from was settled elsewhere (a replaced item, a threshold invoice).
        $start = $item->usage_from && $item->usage_from->greaterThan($start) ? $item->usage_from : $start;

        $details = [
            'source' => $price->meter_id ? 'meter' : 'usage_records',
            'meter' => $price->meter_id,
            'aggregation' => $price->aggregate_usage ?? 'sum',
            'start' => $start->getTimestamp(),
            'end' => $end->getTimestamp(),
            'events' => 0,
            'value' => '0',
            'quantity' => 0,
            'billed_on_item' => null,
            'computed_at' => now()->getTimestamp(),
        ];

        if (! $price->meter_id) {
            $quantity = $this->legacyQuantity($item, $start, $end, $count);

            return array_replace($details, ['events' => $count, 'value' => (string) $quantity, 'quantity' => $quantity]);
        }

        $meter = BillingMeter::query()->find($price->meter_id);

        if (! $meter) {
            return $details;
        }

        $details['aggregation'] = $meter->aggregation;

        // Usage is not bound to a subscription, so a customer's events bill on their earliest item only.
        if ($earlier = $this->earlierItemOnMeter($item, $price->meter_id)) {
            return array_replace($details, ['billed_on_item' => $earlier]);
        }

        $total = $this->aggregate($meter, $item->subscription->customer_id, $start, $end, $count);

        return array_replace($details, ['events' => $count, 'value' => $total, 'quantity' => $this->quantityOf($total)]);
    }

    /** The invoice clamps the cycle total, never individual events, and bills whole units. */
    public function quantityOf(string $total): int
    {
        return bccomp($total, '0', self::SCALE) <= 0 ? 0 : (int) bcadd(bcadd($total, '0.5', self::SCALE), '0', 0);
    }

    /**
     * Raw aggregate for [$start, $end) as a decimal string; may be negative for sum meters. With $asOf, the data as it
     * stood then: events received by that moment and not yet cancelled at it (how a finalized line is replayed).
     */
    public function aggregate(BillingMeter $meter, string $customerId, CarbonImmutable $start, CarbonImmutable $end, ?int &$count = null, ?CarbonImmutable $asOf = null): string
    {
        $events = MeterEvent::query()
            ->where('billing_meter_id', $meter->id)
            ->where('customer_id', $customerId)
            ->when(
                $asOf,
                fn ($q) => $q->where('created_at', '<=', $asOf)->where(fn ($q) => $q->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $asOf)),
                fn ($q) => $q->whereNull('cancelled_at'),
            )
            ->where('timestamp', '>=', $start)
            ->where('timestamp', '<', $end);

        if ($meter->aggregation === 'last') {
            $count = (clone $events)->count();

            return $this->decimal($events->orderByDesc('timestamp')->orderByDesc('id')->value('value') ?? 0);
        }

        // One range scan for both figures: this runs on every ingested event of a threshold customer.
        $totals = $events->toBase()->selectRaw('count(*) as events, sum(value) as total')->first();
        $count = (int) ($totals->events ?? 0);

        return $meter->aggregation === 'count' ? (string) $count : $this->decimal($totals->total ?? 0);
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
    public function legacyQuantity(SubscriptionItem $item, CarbonImmutable $start, CarbonImmutable $end, ?int &$count = null): int
    {
        $count = 0;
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
            $count++;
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

    /**
     * The item stops billing its meter (its subscription ended or paused, or it was removed). The next item of the
     * customer on that meter becomes the one that bills, from this moment, so usage this item billed is not billed again.
     */
    public function handOver(SubscriptionItem $item, CarbonImmutable $at): void
    {
        $meterId = $item->price?->meter_id;

        if (! $meterId || $this->earlierItemOnMeter($item, $meterId)) {
            return;
        }

        $statuses = array_map(fn (SubscriptionStatus $status) => $status->value, SubscriptionStatus::billable());
        $subscriptionIds = Subscription::query()
            ->where('customer_id', $item->subscription->customer_id)
            ->whereKeyNot($item->subscription_id)
            ->whereIn('status', $statuses)
            ->pluck('id');

        $next = $subscriptionIds->isEmpty() ? null : SubscriptionItem::query()
            ->whereIn('subscription_id', $subscriptionIds)
            ->whereHas('price', fn ($q) => $q->where('meter_id', $meterId))
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($next && (! $next->usage_from || $next->usage_from->lessThan($at))) {
            $next->update(['usage_from' => $at]);
        }
    }

    private function earlierItemOnMeter(SubscriptionItem $item, string $meterId): ?string
    {
        $statuses = array_map(fn (SubscriptionStatus $status) => $status->value, SubscriptionStatus::billable());

        // Start from the customer's subscriptions: the planner otherwise walks every item that shares the meter's price.
        $subscriptionIds = Subscription::query()
            ->where('customer_id', $item->subscription->customer_id)
            ->whereIn('status', $statuses)
            ->pluck('id');

        return $subscriptionIds->isEmpty() ? null : SubscriptionItem::query()
            ->where('id', '!=', $item->id)
            ->whereIn('subscription_id', $subscriptionIds)
            ->whereHas('price', fn ($q) => $q->where('meter_id', $meterId))
            ->where(fn ($q) => $q
                ->where('created_at', '<', $item->created_at)
                ->orWhere(fn ($q) => $q->where('created_at', $item->created_at)->where('id', '<', $item->id)))
            ->orderBy('created_at')
            ->orderBy('id')
            ->value('id');
    }
}
