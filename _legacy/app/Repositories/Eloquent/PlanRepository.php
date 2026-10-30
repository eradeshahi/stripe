<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Plan;
use App\Repositories\Contracts\PlanRepositoryInterface;

final class PlanRepository implements PlanRepositoryInterface
{
    public function findById(string $id): ?Plan
    {
        return Plan::query()->with('features')->find($id);
    }

    public function findByCode(string $code): ?Plan
    {
        return Plan::query()->with('features')->where('code', $code)->first();
    }
}

