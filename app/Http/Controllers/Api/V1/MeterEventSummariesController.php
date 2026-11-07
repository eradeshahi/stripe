<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\UsageAggregator;
use App\Http\Controllers\Controller;
use App\Http\Rules\TenantExists;
use App\Models\BillingMeter;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeterEventSummariesController extends Controller
{
    private const MAX_BUCKETS = 100000;

    public function __construct(private readonly UsageAggregator $usage) {}

    public function index(Request $request, BillingMeter $meter): JsonResponse
    {
        $data = $request->validate([
            'customer' => ['required', 'string', new TenantExists(Customer::class)],
            'start_time' => ['required', 'integer', 'min:0'],
            'end_time' => ['required', 'integer', 'min:0'],
            'value_grouping_window' => ['nullable', 'in:hour,day'],
        ]);

        $from = (int) $data['start_time'];
        $to = (int) $data['end_time'];
        $window = match ($data['value_grouping_window'] ?? null) {
            'hour' => 3600,
            'day' => 86400,
            default => null,
        };

        if ($from % 60 !== 0 || $to % 60 !== 0) {
            throw BillingException::invalid('start_time and end_time must be aligned to the minute.', 'start_time');
        }

        if ($to <= $from) {
            throw BillingException::invalid('end_time must be after start_time.', 'end_time');
        }

        if ($window !== null && ($from % $window !== 0 || $to % $window !== 0)) {
            throw BillingException::invalid('start_time and end_time must be aligned to the :value_grouping_window.', 'value_grouping_window', replace: ['value_grouping_window' => $data['value_grouping_window']]);
        }

        $size = $window ?? ($to - $from);
        $count = intdiv($to - $from, $size);

        if ($count > self::MAX_BUCKETS) {
            throw BillingException::invalid('The requested range has too many windows; use a larger window or a shorter range.', 'value_grouping_window');
        }

        $limit = $this->limit($request);
        $after = $this->cursorIndex($request, 'starting_after', $meter, $data['customer'], $from, $size, $count);
        $before = $this->cursorIndex($request, 'ending_before', $meter, $data['customer'], $from, $size, $count);

        if ($after !== null && $before !== null) {
            throw BillingException::invalid('You may pass only one of starting_after and ending_before.', 'starting_after');
        }

        // Windows are indexed oldest first; the list is newest first.
        if ($before !== null) {
            $indexes = $before + 1 < $count ? range($before + 1, min($before + $limit, $count - 1)) : [];
            $hasMore = $before + $limit < $count - 1;
            $indexes = array_reverse($indexes);
        } else {
            $top = ($after ?? $count) - 1;
            $bottom = max($top - $limit + 1, 0);
            $indexes = $top >= 0 ? range($top, $bottom) : [];
            $hasMore = $bottom > 0;
        }

        $values = $indexes === []
            ? []
            : $this->usage->buckets(
                $meter,
                $data['customer'],
                $from + min($indexes) * $size,
                $from + (max($indexes) + 1) * $size,
                $size,
            );
        $base = $indexes === [] ? 0 : min($indexes);

        return response()->json([
            'object' => 'list',
            'data' => array_map(fn (int $i) => [
                'id' => $this->encode($meter, $data['customer'], $from + $i * $size, $from + ($i + 1) * $size),
                'object' => 'billing.meter_event_summary',
                'aggregated_value' => $this->number($values[$i - $base] ?? '0'),
                'start_time' => $from + $i * $size,
                'end_time' => $from + ($i + 1) * $size,
                'livemode' => $meter->livemode,
                'meter' => $meter->id,
            ], $indexes),
            'has_more' => $hasMore,
            'url' => "/v1/billing/meters/{$meter->id}/event_summaries",
        ]);
    }

    private function limit(Request $request): int
    {
        $limit = $request->query('limit', 10);

        if (! is_numeric($limit) || (int) $limit != $limit || $limit < 1 || $limit > 100) {
            throw BillingException::invalid('Invalid limit: it must be an integer between 1 and 100.', 'limit');
        }

        return (int) $limit;
    }

    private function cursorIndex(Request $request, string $name, BillingMeter $meter, string $customer, int $from, int $size, int $count): ?int
    {
        $cursor = $request->query($name);

        if ($cursor === null || $cursor === '') {
            return null;
        }

        $parts = is_string($cursor) && str_starts_with($cursor, 'mtrusg_')
            ? explode('|', (string) base64_decode(strtr(substr($cursor, 7), '-_', '+/')))
            : [];

        if (count($parts) === 4 && $parts[0] === $meter->id && $parts[1] === $customer
            && ctype_digit($parts[2]) && ($parts[2] - $from) % $size === 0) {
            $index = intdiv($parts[2] - $from, $size);

            if ($index >= 0 && $index < $count) {
                return $index;
            }
        }

        throw BillingException::invalid('Invalid :name.', $name, replace: ['name' => $name]);
    }

    private function encode(BillingMeter $meter, string $customer, int $start, int $end): string
    {
        return 'mtrusg_'.rtrim(strtr(base64_encode("{$meter->id}|{$customer}|{$start}|{$end}"), '+/', '-_'), '=');
    }

    private function number(string $value): int|float
    {
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return str_contains($value, '.') ? (float) $value : (int) $value;
    }
}
