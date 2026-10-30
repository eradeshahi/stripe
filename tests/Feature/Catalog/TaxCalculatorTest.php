<?php

namespace Tests\Feature\Catalog;

use App\Billing\Support\TaxCalculator;
use Tests\TestCase;

class TaxCalculatorTest extends TestCase
{
    private function rate(string $id, string $percentage, bool $inclusive): array
    {
        return ['id' => $id, 'percentage' => $percentage, 'inclusive' => $inclusive];
    }

    public function test_exclusive_tax_is_added_on_top(): void
    {
        $result = (new TaxCalculator)->calculate([['amount' => 500, 'tax_rates' => [$this->rate('txr_a', '25', false)]]]);

        $this->assertSame(125, $result['tax_exclusive']);
        $this->assertSame(625, $result['total']);
        $this->assertSame(500, $result['lines'][0]['tax_amounts'][0]['taxable_amount']);
    }

    public function test_inclusive_tax_is_extracted_from_the_amount(): void
    {
        $result = (new TaxCalculator)->calculate([['amount' => 500, 'tax_rates' => [$this->rate('txr_a', '25', true)]]]);

        $this->assertSame(100, $result['tax_inclusive']);
        $this->assertSame(500, $result['total']);
        $this->assertSame(400, $result['total_tax_amounts'][0]['taxable_amount']);
    }

    public function test_mixed_inclusive_and_exclusive_rates_on_one_line(): void
    {
        $result = (new TaxCalculator)->calculate([
            ['amount' => 450, 'tax_rates' => [$this->rate('txr_i', '5', true), $this->rate('txr_e', '7', false)]],
        ]);

        $this->assertSame([21, 30, 480], [$result['tax_inclusive'], $result['tax_exclusive'], $result['total']]);
    }

    public function test_line_versus_invoice_rounding(): void
    {
        $lines = [
            ['amount' => 100000, 'tax_rates' => [$this->rate('txr_a', '10', true)]],
            ['amount' => 5000, 'tax_rates' => [$this->rate('txr_a', '10', true)]],
        ];

        $perLine = (new TaxCalculator)->calculate($lines);
        $perInvoice = (new TaxCalculator)->calculate($lines, TaxCalculator::INVOICE);

        $this->assertSame(9546, $perLine['tax_inclusive']);
        $this->assertSame(9545, $perInvoice['tax_inclusive']);
        $this->assertSame(9545, $perInvoice['total_tax_amounts'][0]['amount']);
    }

    public function test_exempt_customer_pays_price_minus_included_tax(): void
    {
        $result = (new TaxCalculator)->calculate([
            ['amount' => 10000, 'tax_rates' => [$this->rate('txr_i', '10', true)]],
            ['amount' => 10000, 'tax_rates' => [$this->rate('txr_e', '10', false)]],
        ], exempt: true);

        $this->assertSame([9091, 10000], array_column($result['lines'], 'total'));
        $this->assertSame(0, $result['tax_inclusive'] + $result['tax_exclusive']);
    }
}
