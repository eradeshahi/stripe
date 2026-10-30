<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\SubscriptionItem;
use App\Repositories\Contracts\UsageRepositoryInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class RecordUsageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @param array<string, mixed> $usage
     */
    public function __construct(
        private readonly string $subscriptionItemId,
        private readonly array $usage,
    ) {
    }

    public function handle(UsageRepositoryInterface $usageRepository): void
    {
        $item = SubscriptionItem::query()->find($this->subscriptionItemId);

        if (! $item) {
            throw new ModelNotFoundException('Subscription item not found for usage recording');
        }

        $usageRepository->recordUsage($item, $this->usage);
    }
}

