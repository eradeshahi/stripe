<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Support\DTOs\InvoiceData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

final class InvoiceRepository implements InvoiceRepositoryInterface
{
    public function create(Subscription $subscription, InvoiceData $data): Invoice
    {
        $invoice = $subscription->invoices()->create([
            'invoice_code' => (string) Str::uuid(),
            'status' => 'pending',
            'currency_code' => $data->currency(),
            'billing_period_start' => $data->billingPeriodStart(),
            'billing_period_end' => $data->billingPeriodEnd(),
            'due_at' => $data->dueAt(),
            'metadata' => $data->metadata(),
            'subtotal_cents' => $this->calculateSubtotal($data),
            'amount_due_cents' => $this->calculateTotal($data),
            'discount_total_cents' => $this->calculateDiscountTotal($data),
        ]);

        foreach ($data->lineItems() as $item) {
            $invoice->lineItems()->create([
                'description' => Arr::get($item, 'description'),
                'quantity' => Arr::get($item, 'quantity', 1),
                'unit_amount_cents' => Arr::get($item, 'unit_amount_cents'),
                'total_cents' => Arr::get($item, 'total_cents'),
                'type' => Arr::get($item, 'type', 'plan'),
                'metadata' => Arr::get($item, 'metadata', []),
            ]);
        }

        return $invoice->refresh();
    }

    public function update(Invoice $invoice, array $attributes): Invoice
    {
        $invoice->fill($attributes);
        $invoice->save();

        return $invoice->refresh();
    }

    public function findByCode(string $invoiceCode): ?Invoice
    {
        return Invoice::query()
            ->with(['subscription.customer'])
            ->where('invoice_code', $invoiceCode)
            ->first();
    }

    /**
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $builder = Invoice::query()->with(['subscription', 'lineItems']);

        $builder = $this->applyFilters($builder, $filters);

        return $builder->paginate($perPage);
    }

    private function calculateSubtotal(InvoiceData $data): int
    {
        $subtotal = 0;

        foreach ($data->lineItems() as $item) {
            $subtotal += (int) Arr::get($item, 'total_cents', 0);
        }

        return $subtotal;
    }

    private function calculateDiscountTotal(InvoiceData $data): int
    {
        $discount = 0;

        foreach ($data->lineItems() as $item) {
            if (Arr::get($item, 'type') === 'discount') {
                $discount += (int) Arr::get($item, 'total_cents', 0);
            }
        }

        return $discount;
    }

    private function calculateTotal(InvoiceData $data): int
    {
        return max(0, $this->calculateSubtotal($data) - $this->calculateDiscountTotal($data));
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function applyFilters(Builder $builder, array $filters): Builder
    {
        if (isset($filters['status'])) {
            $builder->where('status', $filters['status']);
        }

        if (isset($filters['due_at_before'])) {
            $builder->where('due_at', '<=', $filters['due_at_before']);
        }

        if (isset($filters['subscription_id'])) {
            $builder->where('subscription_id', $filters['subscription_id']);
        }

        return $builder;
    }
}

