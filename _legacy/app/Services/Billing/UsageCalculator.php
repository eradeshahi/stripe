<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class UsageCalculator
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function collectLineItems(Subscription $subscription, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): array
    {
        return $subscription->items()
            ->where('usage_type', 'metered')
            ->with('usage')
            ->get()
            ->map(fn ($item) => $this->buildLineItem($item->usage, $periodStart, $periodEnd, $item->addon_code))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, mixed> $usages
     * @return array<string, mixed>|null
     */
    private function buildLineItem(Collection $usages, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, ?string $code): ?array
    {
        $periodUsage = $usages->filter(static function ($usage) use ($periodStart, $periodEnd): bool {
            return $usage->period_start >= $periodStart && $usage->period_end <= $periodEnd;
        });

        if ($periodUsage->isEmpty()) {
            return null;
        }

        $quantity = $periodUsage->sum('quantity');
        $unitAmount = (int) ($periodUsage->first()->unit_amount_cents ?? 0);

        return [
            'description' => sprintf('Usage for %s', $code ?? 'metered item'),
            'quantity' => $quantity,
            'unit_amount_cents' => $unitAmount,
            'total_cents' => (int) round($quantity * $unitAmount),
            'type' => 'usage',
            'metadata' => [
                'usage_records' => $periodUsage->pluck('id')->all(),
            ],
        ];
    }
}

