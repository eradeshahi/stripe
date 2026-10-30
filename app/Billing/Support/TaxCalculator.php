<?php

namespace App\Billing\Support;

use App\Models\TaxRate;

/**
 * Splits line amounts into net and tax for inclusive and exclusive rates.
 *
 * A line is ['amount' => int (after discounts), 'tax_rates' => iterable<TaxRate|array{id, percentage, inclusive}>].
 * Several rates of one kind share the same base (no compounding); inclusive tax is extracted first, exclusive
 * tax is charged on what remains. Rounding is half away from zero, either per line or once per rate per invoice.
 */
final class TaxCalculator
{
    private const SCALE = 20;

    public const LINE_ITEM = 'line_item';

    public const INVOICE = 'invoice';

    /**
     * @param  list<array{amount: int, tax_rates?: iterable}>  $lines
     * @return array{
     *     lines: list<array{amount: int, tax_amounts: list<array{amount: int, inclusive: bool, tax_rate: string, taxable_amount: int}>, tax_inclusive: int, tax_exclusive: int, total: int}>,
     *     total_tax_amounts: list<array{amount: int, inclusive: bool, tax_rate: string, taxable_amount: int}>,
     *     tax_inclusive: int, tax_exclusive: int, amount: int, total: int
     * }
     */
    public function calculate(array $lines, string $rounding = self::LINE_ITEM, bool $exempt = false): array
    {
        $byInvoice = $rounding === self::INVOICE;

        $parts = array_map(
            fn (array $line) => $this->split((string) $line['amount'], $this->rates($line['tax_rates'] ?? []), $byInvoice),
            $lines,
        );

        $taxes = array_map(fn (array $set) => array_map(fn (array $p) => PriceCalculator::round($p['tax']), $set), $parts);

        if ($byInvoice) {
            $taxes = $this->roundOncePerRate($lines, $parts, $taxes);
        }

        $result = ['lines' => [], 'total_tax_amounts' => [], 'tax_inclusive' => 0, 'tax_exclusive' => 0, 'amount' => 0, 'total' => 0];
        $perRate = [];

        foreach ($lines as $i => $line) {
            $entries = [];
            $inclusive = $exclusive = 0;

            foreach ($parts[$i] as $j => $part) {
                $tax = $exempt ? 0 : $taxes[$i][$j];
                $taxable = PriceCalculator::round($part['base']);

                $entries[] = ['amount' => $tax, 'inclusive' => $part['inclusive'], 'tax_rate' => $part['tax_rate'], 'taxable_amount' => $taxable];
                $part['inclusive'] ? $inclusive += $tax : $exclusive += $tax;

                $perRate[$part['tax_rate']] ??= ['amount' => 0, 'inclusive' => $part['inclusive'], 'tax_rate' => $part['tax_rate'], 'base' => '0'];
                $perRate[$part['tax_rate']]['amount'] += $tax;
                $perRate[$part['tax_rate']]['base'] = bcadd($perRate[$part['tax_rate']]['base'], $part['base'], self::SCALE);
            }

            // An exempt customer pays no tax; inclusive tax that the price contained is taken off.
            $pulledBack = $exempt ? array_sum(array_map(fn (int $t) => $t, array_filter($taxes[$i], fn ($_, $j) => $parts[$i][$j]['inclusive'], ARRAY_FILTER_USE_BOTH))) : 0;
            $amount = $line['amount'] - $pulledBack;

            $result['lines'][] = [
                'amount' => $amount,
                'tax_amounts' => $entries,
                'tax_inclusive' => $inclusive,
                'tax_exclusive' => $exclusive,
                'total' => $amount + $exclusive,
            ];
            $result['amount'] += $amount;
            $result['tax_inclusive'] += $inclusive;
            $result['tax_exclusive'] += $exclusive;
        }

        foreach ($perRate as $rate) {
            $result['total_tax_amounts'][] = [
                'amount' => $rate['amount'],
                'inclusive' => $rate['inclusive'],
                'tax_rate' => $rate['tax_rate'],
                'taxable_amount' => PriceCalculator::round($rate['base']),
            ];
        }

        $result['total'] = $result['amount'] + $result['tax_exclusive'];

        return $result;
    }

    /**
     * Invoice-level rounding: each rate's tax is the rounded sum of unrounded line taxes; the rounding
     * difference lands on the largest line so line amounts still add up to the invoice tax.
     *
     * @param  list<array{amount: int}>  $lines
     * @param  list<list<array<string, mixed>>>  $parts
     * @param  list<list<int>>  $taxes
     * @return list<list<int>>
     */
    private function roundOncePerRate(array $lines, array $parts, array $taxes): array
    {
        $unrounded = [];

        foreach ($parts as $set) {
            foreach ($set as $part) {
                $unrounded[$part['tax_rate']] = bcadd($unrounded[$part['tax_rate']] ?? '0', $part['tax'], self::SCALE);
            }
        }

        foreach ($unrounded as $rateId => $sum) {
            $target = PriceCalculator::round($sum);
            $current = 0;
            $largest = null;

            foreach ($parts as $i => $set) {
                foreach ($set as $j => $part) {
                    if ($part['tax_rate'] !== $rateId) {
                        continue;
                    }

                    $current += $taxes[$i][$j];

                    if ($largest === null || abs($lines[$i]['amount']) > abs($lines[$largest[0]]['amount'])) {
                        $largest = [$i, $j];
                    }
                }
            }

            if ($largest !== null) {
                $taxes[$largest[0]][$largest[1]] += $target - $current;
            }
        }

        return $taxes;
    }

    /**
     * @param  list<array{id: string, percentage: string, inclusive: bool}>  $rates
     * @return list<array{tax_rate: string, inclusive: bool, tax: string, base: string}>
     */
    private function split(string $amount, array $rates, bool $unrounded): array
    {
        $inclusive = array_values(array_filter($rates, fn (array $r) => $r['inclusive']));
        $exclusive = array_values(array_filter($rates, fn (array $r) => ! $r['inclusive']));

        $shares = array_map(fn (array $r) => bcdiv($r['percentage'], '100', self::SCALE), $inclusive);
        $net = bcdiv($amount, bcadd('1', array_reduce($shares, fn (string $c, string $s) => bcadd($c, $s, self::SCALE), '0'), self::SCALE), self::SCALE);

        $parts = [];
        $inclusiveTotal = '0';

        foreach ($inclusive as $i => $rate) {
            $tax = bcmul($net, $shares[$i], self::SCALE);
            $inclusiveTotal = bcadd($inclusiveTotal, (string) ($unrounded ? $tax : PriceCalculator::round($tax)), self::SCALE);
            $parts[] = ['tax_rate' => $rate['id'], 'inclusive' => true, 'tax' => $tax, 'base' => $net];
        }

        $base = bcsub($amount, $inclusiveTotal, self::SCALE);

        foreach ($exclusive as $rate) {
            $parts[] = [
                'tax_rate' => $rate['id'],
                'inclusive' => false,
                'tax' => bcmul($base, bcdiv($rate['percentage'], '100', self::SCALE), self::SCALE),
                'base' => $base,
            ];
        }

        return $parts;
    }

    /** @return list<array{id: string, percentage: string, inclusive: bool}> */
    private function rates(iterable $rates): array
    {
        $normalized = [];

        foreach ($rates as $rate) {
            $normalized[] = $rate instanceof TaxRate
                ? ['id' => $rate->id, 'percentage' => (string) $rate->percentage, 'inclusive' => (bool) $rate->inclusive]
                : ['id' => $rate['id'], 'percentage' => (string) $rate['percentage'], 'inclusive' => (bool) $rate['inclusive']];
        }

        return $normalized;
    }
}
