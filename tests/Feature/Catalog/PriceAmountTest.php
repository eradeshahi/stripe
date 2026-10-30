<?php

namespace Tests\Feature\Catalog;

use App\Billing\Services\PriceService;
use App\Models\Price;
use Tests\TestCase;

class PriceAmountTest extends TestCase
{
    private function price(array $attributes): Price
    {
        return app(PriceService::class)->create($attributes + [
            'currency' => 'usd',
            'product' => $this->makeProduct()->id,
            'recurring' => ['interval' => 'month'],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function plainTiers(): array
    {
        return [
            ['up_to' => 5, 'unit_amount' => 700],
            ['up_to' => 10, 'unit_amount' => 650],
            ['up_to' => 'inf', 'unit_amount' => 600],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function flatTiers(): array
    {
        return [
            ['up_to' => 5, 'unit_amount' => 500, 'flat_amount' => 1000],
            ['up_to' => 10, 'unit_amount' => 400, 'flat_amount' => 2000],
            ['up_to' => 15, 'unit_amount' => 300, 'flat_amount' => 3000],
            ['up_to' => 20, 'unit_amount' => 200, 'flat_amount' => 4000],
            ['up_to' => 'inf', 'unit_amount' => 100, 'flat_amount' => 5000],
        ];
    }

    public function test_per_unit_amount_with_decimal_rounding(): void
    {
        $this->assertSame(3000, $this->price(['unit_amount' => 1000])->amountForQuantity(3));
        $this->assertSame(2, $this->price(['unit_amount_decimal' => '0.05'])->amountForQuantity(30));
        $this->assertSame(0, $this->price(['unit_amount' => 1000])->amountForQuantity(0));
    }

    public function test_transform_quantity_packages_round_up_or_down(): void
    {
        $up = $this->price(['unit_amount' => 2500, 'transform_quantity' => ['divide_by' => 5, 'round' => 'up']]);
        $down = $this->price(['unit_amount' => 2500, 'transform_quantity' => ['divide_by' => 5, 'round' => 'down']]);

        $this->assertSame(5000, $up->amountForQuantity(8));
        $this->assertSame(2500, $down->amountForQuantity(8));
    }

    public function test_volume_and_graduated_tiers(): void
    {
        $volume = $this->price(['billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => $this->plainTiers()]);
        $graduated = $this->price(['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => $this->plainTiers()]);

        $this->assertSame([3500, 3900, 12000], array_map($volume->amountForQuantity(...), [5, 6, 20]));
        $this->assertSame([4150, 12750], array_map($graduated->amountForQuantity(...), [6, 20]));
    }

    public function test_flat_amounts_and_zero_quantity_bill_the_first_tier_flat_fee(): void
    {
        $volume = $this->price(['billing_scheme' => 'tiered', 'tiers_mode' => 'volume', 'tiers' => $this->flatTiers()]);
        $graduated = $this->price(['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => $this->flatTiers()]);

        $this->assertSame(6600, $volume->amountForQuantity(12));
        $this->assertSame(11100, $graduated->amountForQuantity(12));
        $this->assertSame([1000, 1000], [$volume->amountForQuantity(0), $graduated->amountForQuantity(0)]);
    }
}
