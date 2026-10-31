<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\BillingReason;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\SubscriptionService;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MoneyMathProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->start);
    }

    private function coupon(array $attributes): void
    {
        $this->postJson('/v1/coupons', $attributes, $this->apiHeaders())->assertOk();
    }

    private function cycleInvoice(Subscription $subscription): Invoice
    {
        return Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', BillingReason::SubscriptionCycle)->latest('id')->firstOrFail();
    }

    public function test_upgrading_from_a_free_price_resets_the_anchor_and_invoices_immediately(): void
    {
        $product = $this->makeProduct();
        $subscription = $this->makeSubscription(null, $this->makePrice(['product' => $product, 'unit_amount' => 0]));
        $paid = $this->makePrice(['product' => $product, 'unit_amount' => 1000]);

        $this->travelTo($this->start->addDays(10));
        $updated = app(SubscriptionService::class)->update($subscription, ['items' => [['id' => $subscription->items->first()->id, 'price' => $paid->id]]]);

        $this->assertTrue($updated->current_period_start->equalTo(now()));
        $invoice = Invoice::query()->findOrFail($updated->latest_invoice_id);
        $this->assertSame(BillingReason::SubscriptionUpdate, $invoice->billing_reason);
        $this->assertSame(1000, $invoice->total);
    }

    public function test_upcoming_invoice_drops_a_repeating_discount_that_ends_before_the_renewal(): void
    {
        $this->coupon(['id' => 'rep1m', 'percent_off' => 50, 'duration' => 'repeating', 'duration_in_months' => 1]);
        $subscription = $this->makeSubscription(null, $this->makePrice(), ['coupon' => 'rep1m']);

        $this->travelTo($this->start->addDays(20));

        $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $this->apiHeaders())
            ->assertOk()->assertJsonPath('total', 1000);
    }

    public function test_full_line_credit_note_works_for_tax_exempt_customer_with_inclusive_tax(): void
    {
        $customer = $this->makeCustomer(['tax_exempt' => 'exempt']);
        $headers = $this->apiHeaders();
        $rate = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => true], $headers)->json('id');
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 1200, 'currency' => 'usd', 'tax_rates' => [$rate]], $headers)->assertOk();
        $invoice = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include'], $headers)->json('id');
        $this->postJson("/v1/invoices/{$invoice}/finalize", [], $headers)->assertOk();
        $line = $this->getJson("/v1/invoices/{$invoice}/lines", $headers)->json('data.0.id');

        $this->postJson('/v1/credit_notes', ['invoice' => $invoice, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $line, 'quantity' => 1]]], $headers)
            ->assertOk()->assertJsonPath('total', 1000);
    }

    public function test_once_coupon_is_not_applied_again_after_the_billing_cycle_anchor_stub(): void
    {
        $this->coupon(['id' => 'once50', 'percent_off' => 50, 'duration' => 'once']);
        $subscription = $this->makeSubscription(null, $this->makePrice(['unit_amount' => 3100]), [
            'coupon' => 'once50',
            'billing_cycle_anchor' => $this->start->addDays(10)->getTimestamp(),
        ]);

        $this->assertSame(500, Invoice::query()->findOrFail($subscription->latest_invoice_id)->total);

        $this->travelTo($this->start->addDays(10));
        app(BillingEngine::class)->run();

        $this->assertSame(3100, $this->cycleInvoice($subscription)->total);
    }

    public function test_legacy_set_usage_overwrites_only_its_own_timestamp(): void
    {
        $price = $this->makePrice(['unit_amount' => 10, 'usage_type' => 'metered']);
        $item = $this->makeSubscription(null, [['price' => $price->id]])->items->first();
        $t = $this->start->getTimestamp();

        foreach ([[80, 100, 'increment'], [50, 200, 'set'], [10, 300, 'increment']] as [$quantity, $offset, $action]) {
            $this->postJson("/v1/subscription_items/{$item->id}/usage_records", ['quantity' => $quantity, 'timestamp' => $t + $offset, 'action' => $action], $this->apiHeaders())->assertOk();
        }

        $this->getJson("/v1/subscription_items/{$item->id}/usage_record_summaries", $this->apiHeaders())
            ->assertOk()->assertJsonPath('data.0.total_usage', 140);
    }

    public function test_promotion_code_with_minimum_amount_applies_to_a_large_enough_invoice(): void
    {
        $headers = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $this->coupon(['id' => 'ten', 'percent_off' => 10, 'duration' => 'once']);
        $code = $this->postJson('/v1/promotion_codes', ['coupon' => 'ten', 'code' => 'MIN5', 'restrictions' => ['minimum_amount' => 500, 'minimum_amount_currency' => 'usd']], $headers)->json('id');
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'usd'], $headers)->assertOk();
        $invoice = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include'], $headers)->json('id');

        $this->postJson("/v1/invoices/{$invoice}", ['discounts' => [['promotion_code' => $code]]], $headers)
            ->assertOk()->assertJsonPath('total', 4500);
    }

    public function test_deferred_renewal_keeps_a_repeating_discount_active_when_the_invoice_was_created(): void
    {
        $licensed = $this->makePrice(['unit_amount' => 1000]);
        $metered = $this->makePrice(['unit_amount' => 10, 'usage_type' => 'metered']);
        $subscription = $this->makeSubscription(null, [['price' => $licensed->id, 'quantity' => 1], ['price' => $metered->id]]);
        app(InvoiceService::class)->recordPayment(Invoice::query()->findOrFail($subscription->latest_invoice_id), ['out_of_band' => true]);

        $this->travelTo($this->start->addMinutes(20));
        $this->coupon(['id' => 'rep1b', 'percent_off' => 50, 'duration' => 'repeating', 'duration_in_months' => 1]);
        app(SubscriptionService::class)->update($subscription, ['coupon' => 'rep1b']);
        $item = $subscription->items->firstWhere('price_id', $metered->id);
        $this->postJson("/v1/subscription_items/{$item->id}/usage_records", ['quantity' => 10, 'timestamp' => now()->getTimestamp()], $this->apiHeaders())->assertOk();

        $this->travelTo($this->start->addMonth());
        app(BillingEngine::class)->run();
        $this->assertSame(550, $this->cycleInvoice($subscription)->total);

        $this->travelTo($this->start->addMonth()->addHour()->addSecond());
        app(BillingEngine::class)->run();

        $this->assertSame(['open', 550], [$this->cycleInvoice($subscription)->status->value, $this->cycleInvoice($subscription)->total]);
    }
}
