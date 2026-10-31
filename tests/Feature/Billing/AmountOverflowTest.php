<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\Subscription;
use Tests\TestCase;

class AmountOverflowTest extends TestCase
{
    private const TOO_LARGE = 'The computed amount is too large.';

    public function test_subscription_with_quantity_times_price_near_int_max_is_refused(): void
    {
        // 9e6 * 999999999999 still fits PHP_INT_MAX but is far past the invoice cap.
        $this->postJson('/v1/subscriptions', [
            'customer' => $this->makeCustomer()->id,
            'items' => [['price' => $this->makePrice(['unit_amount' => 999999999999])->id, 'quantity' => 9000000]],
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.message', self::TOO_LARGE);

        $this->assertSame(0, Subscription::query()->count());
    }

    public function test_invoice_items_whose_sum_passes_the_cap_are_refused_and_rolled_back(): void
    {
        $customer = $this->makeCustomer()->id;
        $invoice = $this->postJson('/v1/invoices', ['customer' => $customer], $this->apiHeaders())->assertOk()->json('id');
        $item = ['customer' => $customer, 'currency' => 'usd', 'invoice' => $invoice, 'unit_amount' => 999999999999, 'quantity' => 600];

        $this->postJson('/v1/invoiceitems', $item, $this->apiHeaders())->assertOk();
        $this->postJson('/v1/invoiceitems', $item, $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.message', self::TOO_LARGE);

        $this->assertSame(599999999999400, Invoice::query()->findOrFail($invoice)->total);
    }

    public function test_unit_amount_times_quantity_past_the_cap_is_refused(): void
    {
        $this->postJson('/v1/invoiceitems', [
            'customer' => $this->makeCustomer()->id, 'currency' => 'usd', 'unit_amount' => 999999999999, 'quantity' => 999999,
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.message', self::TOO_LARGE);
    }
}
