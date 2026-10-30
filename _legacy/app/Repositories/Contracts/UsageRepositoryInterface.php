<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\SubscriptionItem;
use App\Models\SubscriptionUsage;

interface UsageRepositoryInterface
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function recordUsage(SubscriptionItem $item, array $attributes): SubscriptionUsage;
}

