<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Plan;

interface PlanRepositoryInterface
{
    public function findById(string $id): ?Plan;

    public function findByCode(string $code): ?Plan;
}

