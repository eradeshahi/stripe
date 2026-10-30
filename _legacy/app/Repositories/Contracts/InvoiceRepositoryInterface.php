<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Support\DTOs\InvoiceData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface InvoiceRepositoryInterface
{
    public function create(Subscription $subscription, InvoiceData $data): Invoice;

    public function update(Invoice $invoice, array $attributes): Invoice;

    public function findByCode(string $invoiceCode): ?Invoice;

    /**
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator;
}

