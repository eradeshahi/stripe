<?php

namespace Tests\Feature\Invoices;

use App\Billing\Services\BillingEngine;
use App\Models\BillingMeter;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class InvoiceVerifyTest extends TestCase
{
    /** Invoices with discounts, exclusive and inclusive tax, a proration, a one-off item and metered usage. */
    private function invoices(): void
    {
        $start = CarbonImmutable::parse('2027-01-01 00:00:00');
        $this->travelTo($start);
        $headers = $this->apiHeaders();

        $vat = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 19, 'inclusive' => false], $headers)->assertOk()->json('id');
        $gst = $this->postJson('/v1/tax_rates', ['display_name' => 'GST', 'percentage' => 10, 'inclusive' => true], $headers)->assertOk()->json('id');
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 15, 'duration' => 'forever'], $headers)->assertOk()->json('id');
        $meter = BillingMeter::create(['display_name' => 'API', 'event_name' => 'api', 'aggregation' => 'sum']);
        $customer = $this->makeCustomer();

        $subscription = $this->postJson('/v1/subscriptions', [
            'customer' => $customer->id,
            'items' => [
                ['price' => $this->makePrice(['unit_amount' => 2999])->id, 'quantity' => 3, 'tax_rates' => [$vat]],
                ['price' => $this->makePrice(['usage_type' => 'metered', 'meter_id' => $meter->id, 'unit_amount' => 7])->id, 'tax_rates' => [$gst]],
            ],
            'discounts' => [['coupon' => $coupon]],
            'payment_behavior' => 'allow_incomplete',
        ], $headers)->assertOk()->json();
        $this->postJson("/v1/invoices/{$subscription['latest_invoice']}/pay", ['payment_reference' => 'bank-1'], $headers)->assertOk();

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'subscription' => $subscription['id'], 'amount' => 1234, 'currency' => 'usd', 'description' => 'Setup'], $headers)->assertOk();

        $this->travelTo($start->addDays(9));
        $this->postJson('/v1/billing/meter_events', ['event_name' => 'api', 'payload' => ['stripe_customer_id' => $customer->id, 'value' => '333']], $headers)->assertOk();
        $licensed = collect($subscription['items']['data'])->first(fn ($item) => $item['price']['recurring']['usage_type'] === 'licensed');
        $this->postJson("/v1/subscriptions/{$subscription['id']}", ['items' => [['id' => $licensed['id'], 'quantity' => 5]], 'proration_behavior' => 'create_prorations'], $headers)->assertOk();

        $this->travelTo($start->addMonth()->addMinute());
        app(BillingEngine::class)->run();
        $this->travelTo($start->addMonth()->addMinutes(70));
        app(BillingEngine::class)->run();
    }

    public function test_every_finalized_invoice_replays_to_what_it_stored(): void
    {
        $this->invoices();

        $this->assertGreaterThanOrEqual(2, Invoice::query()->whereNotNull('finalized_at')->count());
        $this->assertTrue(InvoiceLineItem::query()->whereNotNull('usage')->exists());
        $this->artisan('billing:invoices:verify', ['--days' => 400])->assertSuccessful()
            ->expectsOutputToContain('0 with differences, 0 not replayable')
            ->doesntExpectOutputToContain('Replayed 0 invoice');
    }

    public function test_a_stored_amount_that_no_longer_follows_from_its_inputs_is_reported(): void
    {
        $this->invoices();

        $line = InvoiceLineItem::query()->whereNotNull('usage')->firstOrFail();
        $line->forceFill(['tax_amount' => $line->tax_amount + 1, 'quantity' => $line->quantity + 1])->saveQuietly();

        $this->artisan('billing:invoices:verify', ['--days' => 400])->assertFailed()
            ->expectsOutputToContain("line {$line->id} tax_amount")
            ->expectsOutputToContain("line {$line->id} usage");
    }
}
