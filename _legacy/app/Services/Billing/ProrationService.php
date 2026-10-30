<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Subscription;
use Carbon\CarbonImmutable;

final class ProrationService
{
    /**
     * @param array<string, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    public function calculate(Subscription $subscription, array $options = []): array
    {
        $changes = $options['plan_changes'] ?? null;

        if (! $changes) {
            return [];
        }

        $prorationDate = CarbonImmutable::parse($options['proration_date'] ?? now());

        $remainingDays = $subscription->billing_cycle_anchor
            ? $subscription->billing_cycle_anchor->diffInDays($prorationDate)
            : 0;

        $dailyRate = ($subscription->plan->base_amount_cents / max($subscription->plan->interval_count, 1)) / 30;
        $creditAmount = (int) round($dailyRate * $remainingDays);

        return [
            [
                'description' => 'Proration credit',
                'quantity' => 1,
                'unit_amount_cents' => -$creditAmount,
                'total_cents' => -$creditAmount,
                'type' => 'credit',
                'metadata' => [
                    'proration_date' => $prorationDate->toIso8601String(),
                ],
            ],
        ];
    }
}

