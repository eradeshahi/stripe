<?php

namespace Tests\Feature\PricingTax;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CurrencyOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sessions and links that take a payment now need a gateway (docs/features/payment-gateways.md).
        config(['billing.payments.default' => 'fake']);
    }

    /** @return array<string, mixed> */
    private function price(array $params = []): array
    {
        return $this->postJson('/v1/prices', $params + [
            'currency' => 'usd',
            'unit_amount' => 1000,
            'recurring' => ['interval' => 'month'],
            'product_data' => ['name' => 'Pro'],
            'currency_options' => ['eur' => ['unit_amount' => 900, 'tax_behavior' => 'exclusive']],
        ], $this->apiHeaders())->assertOk()->json();
    }

    private function invoiceOf(Subscription $subscription): Invoice
    {
        return Invoice::query()->findOrFail($subscription->latest_invoice_id);
    }

    public function test_currency_options_are_stored_expandable_and_updatable(): void
    {
        $price = $this->price();
        $this->assertArrayNotHasKey('currency_options', $price);

        $this->getJson("/v1/prices/{$price['id']}?expand[]=currency_options", $this->apiHeaders())
            ->assertOk()
            ->assertJsonPath('currency_options.eur.unit_amount', 900)
            ->assertJsonPath('currency_options.eur.unit_amount_decimal', '900')
            ->assertJsonPath('currency_options.eur.tax_behavior', 'exclusive');

        $this->getJson('/v1/prices?expand[]=data.currency_options', $this->apiHeaders())
            ->assertOk()->assertJsonPath('data.0.currency_options.eur.unit_amount', 900);

        $this->postJson("/v1/prices/{$price['id']}", ['currency_options' => ['gbp' => ['unit_amount' => 800], 'eur' => null]], $this->apiHeaders())->assertOk();

        $options = $this->getJson("/v1/prices/{$price['id']}?expand[]=currency_options", $this->apiHeaders())->json('currency_options');
        $this->assertSame(['gbp'], array_keys($options));
        $this->assertSame(800, $options['gbp']['unit_amount']);
    }

    public function test_an_option_that_subscriptions_bill_in_cannot_be_removed(): void
    {
        $price = $this->price();
        $subscription = $this->makeSubscription($this->makeCustomer(['currency' => 'eur']), [['price' => $price['id'], 'quantity' => 1]]);

        $this->postJson("/v1/prices/{$price['id']}", ['currency_options' => ['eur' => '']], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'currency_options[eur]');
        $this->getJson("/v1/subscriptions/{$subscription->id}", $this->apiHeaders())->assertOk()->assertJsonPath('items.data.0.plan.amount', 900);

        $this->deleteJson("/v1/subscriptions/{$subscription->id}", [], $this->apiHeaders())->assertOk();
        $this->postJson("/v1/prices/{$price['id']}", ['currency_options' => ['eur' => '']], $this->apiHeaders())->assertOk();
    }

    public function test_currency_options_are_validated(): void
    {
        $headers = $this->apiHeaders();
        $base = ['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']];

        $this->postJson('/v1/prices', $base + ['currency_options' => ['usd' => ['unit_amount' => 5]]], $headers)->assertStatus(400)->assertJsonPath('error.param', 'currency_options[usd]');
        $this->postJson('/v1/prices', $base + ['currency_options' => ['eur' => ['unit_amount' => 5, 'unit_amount_decimal' => '5']]], $headers)->assertStatus(400);
        $this->postJson('/v1/prices', $base + ['currency_options' => ['eur' => ['tiers' => [['up_to' => 'inf', 'unit_amount' => 5]]]]], $headers)->assertStatus(400);
        $this->postJson('/v1/prices', $base + ['currency_options' => ['euro' => ['unit_amount' => 5]]], $headers)->assertStatus(400);
    }

    public function test_subscription_bills_in_the_customer_currency_with_tiers(): void
    {
        $price = $this->price([
            'unit_amount' => null,
            'billing_scheme' => 'tiered',
            'tiers_mode' => 'graduated',
            'tiers' => [['up_to' => 5, 'unit_amount' => 100], ['up_to' => 'inf', 'unit_amount' => 80]],
            'currency_options' => ['eur' => ['tiers' => [['up_to' => 5, 'unit_amount' => 90], ['up_to' => 'inf', 'unit_amount' => 70]]]],
        ]);
        $items = [['price' => $price['id'], 'quantity' => 8]];

        $euro = $this->makeSubscription($this->makeCustomer(['currency' => 'eur']), $items);
        $this->assertSame('eur', $euro->currency);
        // 5 x 90 + 3 x 70
        $this->assertSame([660, 'eur'], [$this->invoiceOf($euro)->total, $this->invoiceOf($euro)->currency]);

        $dollar = $this->makeSubscription($this->makeCustomer(), $items);
        // 5 x 100 + 3 x 80
        $this->assertSame([740, 'usd'], [$this->invoiceOf($dollar)->total, $this->invoiceOf($dollar)->currency]);
    }

    public function test_the_requested_currency_must_be_supported_and_match_the_customer(): void
    {
        $price = $this->price();
        $create = fn (array $params, ?string $currency = null) => $this->postJson('/v1/subscriptions', $params + [
            'customer' => $this->makeCustomer($currency ? ['currency' => $currency] : [])->id,
            'items' => [['price' => $price['id'], 'quantity' => 3]],
            'collection_method' => 'send_invoice',
            'days_until_due' => 7,
        ], $this->apiHeaders());

        $created = $create(['currency' => 'eur'])->assertOk()->assertJsonPath('currency', 'eur');
        // 3 x 900, and the customer is now billed in euro
        $this->assertSame(2700, Invoice::query()->where('subscription_id', $created->json('id'))->value('total'));
        $this->assertSame('eur', Subscription::query()->findOrFail($created->json('id'))->customer->currency);

        $create(['currency' => 'gbp'])->assertStatus(400)->assertJsonPath('error.param', 'items');
        $create(['currency' => 'eur'], 'usd')->assertStatus(400);
        $create([], 'gbp')->assertStatus(400)->assertJsonPath('error.param', 'items');
    }

    public function test_prorations_and_previews_use_the_currency_option(): void
    {
        $price = $this->price();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:00:00'));
        $subscription = $this->makeSubscription($this->makeCustomer(['currency' => 'eur']), [['price' => $price['id'], 'quantity' => 1]]);
        $itemId = $subscription->items()->value('id');

        $this->travelTo(CarbonImmutable::parse('2026-11-16 00:00:00'));
        $this->postJson("/v1/subscriptions/{$subscription->id}", ['items' => [['id' => $itemId, 'quantity' => 3]]], $this->apiHeaders())->assertOk();

        // Half a period left: 900 x 1 credited, 900 x 3 charged, both halved.
        $this->assertSame([-450, 1350], InvoiceItem::query()->where('subscription_id', $subscription->id)->orderBy('amount')->pluck('amount')->all());
        $this->assertSame('eur', InvoiceItem::query()->where('subscription_id', $subscription->id)->value('currency'));

        // Next period 3 x 900 plus the pending prorations.
        $this->postJson('/v1/invoices/create_preview', ['subscription' => $subscription->id], $this->apiHeaders())
            ->assertOk()->assertJsonPath('currency', 'eur')->assertJsonPath('total', 3600);

        $this->postJson('/v1/invoices/create_preview', ['customer' => $subscription->customer_id, 'subscription_details' => ['items' => [['price' => $price['id'], 'quantity' => 2]]], 'currency' => 'gbp'], $this->apiHeaders())
            ->assertStatus(400);
    }

    public function test_checkout_and_one_off_invoice_items_use_the_currency_option(): void
    {
        $price = $this->price();
        $session = fn (array $params) => $this->postJson('/v1/checkout/sessions', $params + [
            'mode' => 'subscription',
            'line_items' => [['price' => $price['id'], 'quantity' => 2]],
            'success_url' => 'https://shop.example.com/done',
        ], $this->apiHeaders());

        $session(['currency' => 'eur'])->assertOk()->assertJsonPath('currency', 'eur')->assertJsonPath('amount_subtotal', 1800);
        $session(['customer' => $this->makeCustomer(['currency' => 'eur'])->id])->assertOk()->assertJsonPath('currency', 'eur')->assertJsonPath('amount_total', 1800);
        $session([])->assertOk()->assertJsonPath('currency', 'usd')->assertJsonPath('amount_subtotal', 2000);
        $session(['currency' => 'gbp'])->assertStatus(400);

        $oneTime = $this->price(['recurring' => null, 'unit_amount' => 5000, 'currency_options' => ['eur' => ['unit_amount' => 4500]]]);
        $customer = $this->makeCustomer(['currency' => 'eur']);

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'price' => $oneTime['id'], 'quantity' => 2], $this->apiHeaders())
            ->assertOk()->assertJsonPath('amount', 9000)->assertJsonPath('currency', 'eur');
    }
}
