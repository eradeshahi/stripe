<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Subscription;
use App\Support\DTOs\SubscriptionData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface SubscriptionRepositoryInterface
{
    public function create(SubscriptionData $data): Subscription;

    public function update(Subscription $subscription, SubscriptionData $data): Subscription;

    public function findById(string $id): ?Subscription;

    /**
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator;
}

