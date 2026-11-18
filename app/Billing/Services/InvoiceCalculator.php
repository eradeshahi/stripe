<?php

namespace App\Billing\Services;

use App\Billing\Support\Amount;
use App\Billing\Support\TaxCalculator;
use App\Models\Discount;
use App\Models\TaxRate;

/**
 * Pure money math for an invoice: line discounts first, then invoice-level discounts, then pretax credits (credit
 * grants applied at finalization), then tax on what is left.
 * Used for persisted invoices and for previews alike.
 */
class InvoiceCalculator
{
    /**
     * Stamped on every invoice at finalization. Bump it in any change that makes the same inputs produce other
     * amounts (rounding, proration, usage aggregation, the discount/credit/tax order), so older invoices stay explainable.
     */
    public const VERSION = 1;

    public function __construct(private readonly DiscountService $discounts) {}

    /**
     * @param  list<array{amount: int, product_id?: ?string, discountable?: bool, discount_ids?: ?array, tax_rate_ids?: ?array, pretax_credit?: int}>  $lines
     * @param  iterable<Discount>  $invoiceDiscounts
     * @param  list<string>  $defaultTaxRates
     * @return array{
     *     lines: list<array{exempt_amount: int, discount_amount: int, discount_amounts: list<array{discount: string, amount: int}>, tax_amount: int, taxes: list<array<string, mixed>>}>,
     *     subtotal: int, subtotal_excluding_tax: int, discount_total: int, discount_amounts: list<array{amount: int, discount: string}>,
     *     taxes: list<array<string, mixed>>, tax: int, total: int, total_excluding_tax: int
     * }
     */
    public function compute(array $lines, iterable $invoiceDiscounts, string $currency, array $defaultTaxRates = [], bool $taxExempt = false): array
    {
        $lines = array_values($lines);
        $lineDiscounts = $this->lineDiscounts($lines);
        $net = [];
        $applied = [];
        $totals = [];

        foreach ($lines as $i => $line) {
            $own = [];

            foreach ($line['discount_ids'] ?? [] as $id) {
                if (isset($lineDiscounts[$id])) {
                    $own[] = $lineDiscounts[$id];
                }
            }

            $row = $this->row($line, $line['amount']);
            $result = $own ? $this->discounts->allocateAll([$row], $own, $currency) : ['lines' => [[]], 'totals' => []];

            $applied[$i] = $result['lines'][0];
            $net[$i] = $line['amount'] - array_sum(array_column($applied[$i], 'amount'));
            $totals = $this->merge($totals, $result['totals']);
        }

        $rows = [];

        foreach ($lines as $i => $line) {
            $rows[$i] = $this->row($line, $net[$i]);
        }

        $result = $this->discounts->allocateAll($rows, $invoiceDiscounts, $currency);

        foreach ($result['lines'] as $i => $entries) {
            foreach ($entries as $entry) {
                $applied[$i][] = $entry;
                $net[$i] -= $entry['amount'];
            }
        }

        $totals = $this->merge($totals, $result['totals']);

        foreach ($lines as $i => $line) {
            $net[$i] -= $line['pretax_credit'] ?? 0;
        }

        $rates = $this->rates($lines, $defaultTaxRates);
        $tax = (new TaxCalculator)->calculate(
            array_map(fn (array $line, int $i) => [
                'amount' => $net[$i],
                'tax_rates' => array_filter(array_map(fn (string $id) => $rates[$id] ?? null, ($line['tax_rate_ids'] ?? []) ?: $defaultTaxRates)),
            ], $lines, array_keys($lines)),
            TaxCalculator::LINE_ITEM,
            $taxExempt,
        );

        // A tax-exempt customer is not charged the inclusive tax, so it comes off the subtotal too.
        $exempt = array_map(fn (array $row, int $i) => $net[$i] - $row['amount'], $tax['lines'], array_keys($tax['lines']));
        $subtotal = Amount::sum(array_column($lines, 'amount')) - array_sum($exempt);
        $total = Amount::check($tax['total']);

        return [
            'lines' => array_map(fn (array $row, int $i) => [
                'exempt_amount' => $exempt[$i],
                'discount_amount' => array_sum(array_column($applied[$i], 'amount')),
                'discount_amounts' => $applied[$i],
                'tax_amount' => $row['tax_exclusive'],
                'taxes' => $row['tax_amounts'],
            ], $tax['lines'], array_keys($tax['lines'])),
            'subtotal' => $subtotal,
            'subtotal_excluding_tax' => $subtotal - $tax['tax_inclusive'],
            'discount_total' => array_sum($totals),
            'discount_amounts' => array_map(fn (string $id, int $amount) => ['amount' => $amount, 'discount' => $id], array_keys($totals), $totals),
            'taxes' => $tax['total_tax_amounts'],
            'tax' => $tax['tax_exclusive'],
            'total' => $total,
            'total_excluding_tax' => $total - $tax['tax_exclusive'] - $tax['tax_inclusive'],
        ];
    }

    /** @return array{amount: int, product_id: ?string, discountable: bool} */
    private function row(array $line, int $amount): array
    {
        return ['amount' => $amount, 'product_id' => $line['product_id'] ?? null, 'discountable' => $line['discountable'] ?? true];
    }

    /**
     * @param  array<string, int>  $into
     * @param  array<string, int>  $add
     * @return array<string, int>
     */
    private function merge(array $into, array $add): array
    {
        foreach ($add as $id => $amount) {
            $into[$id] = ($into[$id] ?? 0) + $amount;
        }

        return $into;
    }

    /** @return array<string, Discount> */
    private function lineDiscounts(array $lines): array
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn (array $l) => $l['discount_ids'] ?? [], $lines) ?: [[]])));

        return $ids ? Discount::withTrashed()->with('coupon')->whereIn('id', $ids)->get()->keyBy('id')->all() : [];
    }

    /** @return array<string, TaxRate> */
    private function rates(array $lines, array $defaults): array
    {
        $ids = array_values(array_unique(array_merge($defaults, ...array_map(fn (array $l) => $l['tax_rate_ids'] ?? [], $lines))));

        return $ids ? TaxRate::query()->whereIn('id', $ids)->get()->keyBy('id')->all() : [];
    }
}
