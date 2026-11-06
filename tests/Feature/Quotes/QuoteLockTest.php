<?php

namespace Tests\Feature\Quotes;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\PromotionCode;
use App\Models\Quote;
use App\Models\TaxRate;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\TaxSettings;
use Tests\TestCase;

/** Finalizing a quote locks what its totals depend on: whatever changes before acceptance, the invoice equals the quote. */
class QuoteLockTest extends TestCase
{
    private Customer $customer;

    private Price $monthly;

    private Price $setup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeCustomer();
        $this->monthly = $this->makePrice(['unit_amount' => 1000, 'product' => $this->makeProduct(['name' => 'Pro plan'])]);
        $this->setup = $this->makePrice(['unit_amount' => 500, 'type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'product' => $this->makeProduct(['name' => 'Onboarding'])]);
    }

    /** @param  array<string, mixed>  $params */
    private function open(array $params = []): array
    {
        $quote = $this->postJson('/v1/quotes', $params + ['customer' => $this->customer->id], $this->apiHeaders())->assertOk()->json();

        return $this->postJson("/v1/quotes/{$quote['id']}/finalize", [], $this->apiHeaders())->assertOk()->json();
    }

    private function accept(array $quote): Invoice
    {
        $accepted = $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertOk()->json();

        return Invoice::query()->with('lines')->findOrFail($accepted['invoice']);
    }

    private function subscriptionLines(): array
    {
        return [['price' => $this->monthly->id, 'quantity' => 2], ['price' => $this->setup->id, 'quantity' => 1]];
    }

    public function test_subscription_quote_keeps_names_tax_rates_and_coupon_after_they_change(): void
    {
        $vat = TaxRate::create(['display_name' => 'VAT', 'percentage' => '10', 'inclusive' => false]);
        $this->customer->update(['default_tax_rates' => [$vat->id]]);
        $coupon = Coupon::create(['public_id' => 'FIVE', 'name' => 'Five off', 'amount_off' => 500, 'currency' => 'usd', 'duration' => 'once']);

        // 2 x 1000 + 500 = 2500; 500 off = 2000; 10% tax = 200; total 2200.
        $quote = $this->open(['line_items' => $this->subscriptionLines(), 'discounts' => [['coupon' => 'FIVE']]]);
        $this->assertSame([2500, 500, 200, 2200], [$quote['amount_subtotal'], $quote['total_details']['amount_discount'], $quote['total_details']['amount_tax'], $quote['amount_total']]);

        $this->monthly->product->update(['name' => 'Renamed plan']);
        $this->setup->product->update(['name' => 'Renamed setup']);
        $vat->update(['active' => false]);
        $other = TaxRate::create(['display_name' => 'Sales tax', 'percentage' => '25', 'inclusive' => false]);
        $this->customer->update(['default_tax_rates' => [$other->id]]);
        $coupon->update(['redeem_by' => now()->subDay()]);
        $coupon->delete();

        $invoice = $this->accept($quote);

        $this->assertSame([2500, 500, 200, 2200, 2200], [$invoice->subtotal, $invoice->total_discount_amount, $invoice->tax, $invoice->total, $invoice->amount_due]);
        $this->assertEqualsCanonicalizing(['2 × Pro plan', '1 × Onboarding'], $invoice->lines->pluck('description')->all());
        $this->assertSame([$vat->id], array_column($invoice->total_taxes, 'tax_rate'));
        $this->assertSame(1, Coupon::withTrashed()->find($coupon->id)->times_redeemed);
    }

    public function test_one_time_quote_keeps_its_untaxed_total_and_discount_after_they_change(): void
    {
        $coupon = Coupon::create(['public_id' => 'TEN', 'name' => 'Ten off', 'percent_off' => 10, 'duration' => 'once']);
        $code = PromotionCode::create(['coupon_id' => $coupon->id, 'code' => 'TEN']);

        // 2 x 500 = 1000; 10% off = 100; no tax at finalization: total 900.
        $quote = $this->open(['line_items' => [['price' => $this->setup->id, 'quantity' => 2]], 'discounts' => [['promotion_code' => $code->id]]]);
        $this->assertSame(900, $quote['amount_total']);

        $this->setup->product->update(['name' => 'Renamed setup']);
        $code->update(['active_flag' => false]);
        $coupon->delete();
        $this->customer->update(['default_tax_rates' => [TaxRate::create(['display_name' => 'Late tax', 'percentage' => '25', 'inclusive' => false])->id]]);

        $invoice = $this->accept($quote);

        $this->assertSame([1000, 100, 0, 900, 900], [$invoice->subtotal, $invoice->total_discount_amount, $invoice->tax, $invoice->total, $invoice->amount_due]);
        $this->assertSame(['Onboarding'], $invoice->lines->pluck('description')->all());
    }

    public function test_automatic_tax_result_is_locked_against_settings_registrations_rules_and_address(): void
    {
        $this->customer->update(['address' => ['country' => 'IR', 'city' => 'Tehran', 'line1' => 'Valiasr 1']]);
        TaxRegistration::create(['country' => 'IR', 'active_from' => now()->subDay()]);
        TaxRule::create(['country' => 'IR', 'percentage' => '10', 'display_name' => 'VAT', 'tax_type' => 'vat', 'active' => true]);
        $prices = [['price' => $this->setup->id, 'quantity' => 4]];
        $withPlan = [['price' => $this->monthly->id, 'quantity' => 10], ['price' => $this->setup->id, 'quantity' => 4]];

        // Plan 10 000 + setup 2 000 = 12 000, 10% = 1 200: 13 200. Setup alone: 2 000 + 200 = 2 200.
        $first = $this->open(['line_items' => $withPlan, 'automatic_tax' => ['enabled' => true]]);
        $second = $this->open(['line_items' => $prices, 'automatic_tax' => ['enabled' => true]]);
        $this->assertSame([13200, 1200, true, 'complete'], [$first['amount_total'], $first['total_details']['amount_tax'], $first['automatic_tax']['enabled'], $first['automatic_tax']['status']]);
        $this->assertSame(2200, $second['amount_total']);

        TaxSettings::create(['default_tax_behavior' => 'inclusive']);
        TaxRule::query()->update(['percentage' => '20']);
        TaxRegistration::query()->update(['expires_at' => now()->subHour()]);
        $this->customer->update(['address' => ['country' => 'DE', 'city' => 'Berlin', 'line1' => 'Str 1']]);

        // The changes would now matter to a new quote: Germany has no registration, so no tax at all.
        $this->assertSame(12000, $this->postJson('/v1/quotes', ['customer' => $this->customer->id, 'line_items' => $withPlan, 'automatic_tax' => ['enabled' => true]], $this->apiHeaders())->json('amount_total'));

        $invoice = $this->accept($first);
        $this->assertSame([12000, 1200, 13200, 13200, 'complete'], [$invoice->subtotal, $invoice->tax, $invoice->total, $invoice->amount_due, $invoice->automatic_tax_status]);
        $this->assertEqualsCanonicalizing([10000, 2000], $invoice->lines->pluck('amount')->all());
        $this->assertEqualsCanonicalizing([1000, 200], $invoice->lines->pluck('tax_amount')->all());

        $once = $this->accept($second);
        $this->assertSame([2000, 200, 2200, 2200], [$once->subtotal, $once->tax, $once->total, $once->amount_due]);
    }

    public function test_automatic_tax_needs_a_location_to_finalize(): void
    {
        $draft = $this->postJson('/v1/quotes', ['customer' => $this->customer->id, 'line_items' => $this->subscriptionLines(), 'automatic_tax' => ['enabled' => true]], $this->apiHeaders())
            ->assertOk()->assertJsonPath('automatic_tax.status', 'requires_location_inputs')->json();

        $this->postJson("/v1/quotes/{$draft['id']}/finalize", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'customer_tax_location_invalid');
        $this->assertSame('draft', Quote::query()->findOrFail($draft['id'])->status);
    }

    public function test_acceptance_is_refused_when_the_customer_became_tax_exempt(): void
    {
        $vat = TaxRate::create(['display_name' => 'VAT', 'percentage' => '10', 'inclusive' => false]);
        $this->customer->update(['default_tax_rates' => [$vat->id]]);
        $quote = $this->open(['line_items' => $this->subscriptionLines()]);

        $this->customer->update(['tax_exempt' => 'exempt']);

        $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_tax_status_changed');
        $this->assertSame('open', Quote::query()->findOrFail($quote['id'])->status);
    }

    public function test_archived_prices_and_products_still_accept_and_bill_the_locked_terms(): void
    {
        $quote = $this->open(['line_items' => $this->subscriptionLines()]);
        $this->assertSame(2500, $quote['amount_total']);

        // The recurring price is archived, the one-time price's product is archived.
        $this->monthly->update(['active' => false]);
        $this->setup->product->update(['active' => false]);

        $invoice = $this->accept($quote);

        // 2 x 1000 + 1 x 500 = 2500.
        $this->assertSame([2500, 2500, 2500], [$invoice->subtotal, $invoice->total, $invoice->amount_due]);
        $this->assertEqualsCanonicalizing([2000, 500], $invoice->lines->pluck('amount')->all());
        $this->assertSame(1, $invoice->customer->subscriptions()->count());
    }

    public function test_archived_price_accepts_a_one_time_quote(): void
    {
        $quote = $this->open(['line_items' => [['price' => $this->setup->id, 'quantity' => 3]]]);
        $this->setup->update(['active' => false]);

        $invoice = $this->accept($quote);

        $this->assertSame([1500, 1500], [$invoice->total, $invoice->amount_due]);
    }

    public function test_archived_price_still_cannot_be_used_outside_the_quote(): void
    {
        $quote = $this->open(['line_items' => $this->subscriptionLines()]);
        $this->monthly->update(['active' => false]);
        $this->accept($quote);

        $this->postJson('/v1/quotes', ['customer' => $this->customer->id, 'line_items' => [['price' => $this->monthly->id]]], $this->apiHeaders())
            ->assertStatus(400);
        $this->postJson('/v1/subscriptions', ['customer' => $this->customer->id, 'items' => [['price' => $this->monthly->id]]], $this->apiHeaders())
            ->assertStatus(400);
    }

    public function test_acceptance_is_refused_when_a_price_row_or_the_customer_is_gone(): void
    {
        $gonePrice = $this->open(['line_items' => [['price' => $this->setup->id]]]);
        $goneCustomer = $this->open(['line_items' => [['price' => $this->setup->id]]]);

        Price::query()->whereKey($this->setup->id)->delete();
        $this->postJson("/v1/quotes/{$gonePrice['id']}/accept", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_price_unavailable');

        $this->customer->delete();
        $this->postJson("/v1/quotes/{$goneCustomer['id']}/accept", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_customer_unavailable');
        $this->assertSame('open', Quote::query()->findOrFail($goneCustomer['id'])->status);
    }
}
