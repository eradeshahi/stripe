<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\SubscriptionItem;
use App\Models\SubscriptionUsage;
use App\Repositories\Contracts\UsageRepositoryInterface;

final class UsageRepository implements UsageRepositoryInterface
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function recordUsage(SubscriptionItem $item, array $attributes): SubscriptionUsage
    {
        return $item->usage()->create($attributes);
    }
}

