<?php

namespace Tests\Feature\PricingTax;

use App\Billing\Services\BillingEngine;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\TaxRate;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\TaxSettings;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AutomaticTaxTest extends TestCase
{
    private function register(string $country = 'IR', ?string $state = null, array $extra = []): void
    {
        TaxRegistration::create($extra + ['country' => $country, 'state' => $state, 'active_from' => now()->subDay()]);
    }

    private function rule(string $country = 'IR', string $percentage = '10', ?string $state = null, string $name = 'VAT'): TaxRule
    {
        return TaxRule::create(['country' => $country, 'state' => $state, 'percentage' => $percentage, 'display_name' => $name, 'tax_type' => 'vat', 'active' => true]);
    }

    private function iranian(array $address = []): Customer
    {
        return $this->makeCustomer(['address' => $address + ['country' => 'IR', 'city' => 'Tehran', 'line1' => 'Valiasr 1']]);
    }

    /** A draft with one 10 000 item for the customer, automatic tax on. */
    private function draft(Customer $customer, int $amount = 10000, ?string $price = null): TestResponse
    {
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'currency' => 'usd'] + ($price ? ['price' => $price] : ['amount' => $amount]), $this->apiHeaders())->assertOk();

        return $this->postJson('/v1/invoices', [
            'customer' => $customer->id, 'currency' => 'usd', 'pending_invoice_items_behavior' => 'include', 'automatic_tax' => ['enabled' => true],
        ], $this->apiHeaders());
    }

    public function test_exclusive_tax_is_added_at_the_rate_of_the_customers_country(): void
    {
        $this->register();
        $this->rule();

        $invoice = $this->draft($this->iranian())->assertOk()
            ->assertJsonPath('automatic_tax.enabled', true)
            ->assertJsonPath('automatic_tax.status', 'complete')
            ->assertJsonPath('subtotal', 10000)
            ->assertJsonPath('total_taxes.0.amount', 1000)
            ->assertJsonPath('total', 11000)
            ->assertJsonPath('total_taxes.0.amount', 1000)
            ->assertJsonPath('total_taxes.0.tax_behavior', 'exclusive')
            ->assertJsonPath('lines.data.0.taxes.0.amount', 1000)
            ->json();

        $rate = TaxRate::query()->findOrFail($invoice['total_taxes'][0]['tax_rate_details']['tax_rate']);
        $this->assertSame([true, false, 'IR', 'VAT', '10.0000'], [$rate->automatic, $rate->inclusive, $rate->country, $rate->display_name, (string) $rate->percentage]);
        $this->getJson('/v1/tax_rates', $this->apiHeaders())->assertOk()->assertJsonCount(0, 'data');

        $finalized = $this->postJson("/v1/invoices/{$invoice['id']}/finalize", [], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'open')->assertJsonPath('total', 11000)->assertJsonPath('amount_due', 11000)->json();
        $this->assertSame($rate->id, $finalized['total_taxes'][0]['tax_rate_details']['tax_rate']);

        $this->postJson('/v1/invoices/create_preview', [
            'customer' => $invoice['customer'], 'currency' => 'usd', 'invoice_items' => [['amount' => 20000]], 'automatic_tax' => ['enabled' => true],
        ], $this->apiHeaders())->assertOk()->assertJsonPath('automatic_tax.status', 'complete')->assertJsonPath('total_taxes.0.amount', 2000)->assertJsonPath('total', 22000);
    }

    public function test_the_price_tax_behavior_or_the_account_default_decides_inclusive_or_exclusive(): void
    {
        $this->register();
        $this->rule();
        $customer = $this->iranian();
        $price = fn (array $extra = []) => $this->postJson('/v1/prices', ['currency' => 'usd', 'unit_amount' => 11000, 'product_data' => ['name' => 'Setup']] + $extra, $this->apiHeaders())->json('id');

        // 11 000 including 10% tax: 10 000 net, 1 000 tax, nothing added on top.
        $this->draft($customer, price: $price(['tax_behavior' => 'inclusive']))->assertOk()
            ->assertJsonPath('total_taxes.0.tax_behavior', 'inclusive')
            ->assertJsonPath('total_taxes.0.amount', 1000)
            ->assertJsonPath('subtotal_excluding_tax', 10000)
            ->assertJsonPath('total_excluding_tax', 10000)
            ->assertJsonPath('total', 11000);

        // Unspecified: exclusive unless the account says otherwise.
        $this->draft($customer, price: $price())->assertOk()->assertJsonPath('total_taxes.0.amount', 1100)->assertJsonPath('total', 12100);

        TaxSettings::create(['default_tax_behavior' => 'inclusive']);
        $this->draft($customer, price: $price())->assertOk()->assertJsonPath('total_taxes.0.tax_behavior', 'inclusive')->assertJsonPath('total_taxes.0.amount', 1000)->assertJsonPath('total', 11000);
    }

    public function test_no_tax_without_an_active_registration_or_rule_for_the_place(): void
    {
        $customer = $this->iranian();

        $this->rule();
        // A rule alone is not enough: the merchant is not registered in IR.
        $this->draft($customer)->assertOk()->assertJsonPath('automatic_tax.status', 'complete')->assertJsonCount(0, 'total_taxes')->assertJsonPath('total', 10000);

        $this->register('IR', extra: ['active_from' => now()->addDay()]);
        $this->draft($customer)->assertOk()->assertJsonCount(0, 'total_taxes');

        TaxRegistration::query()->delete();
        $this->register('IR', extra: ['active_from' => now()->subDays(3), 'expires_at' => now()->subDay()]);
        $this->draft($customer)->assertOk()->assertJsonCount(0, 'total_taxes');

        TaxRegistration::query()->delete();
        $this->register('DE');
        $this->draft($customer)->assertOk()->assertJsonCount(0, 'total_taxes');

        // Registered but without a rule: nothing to charge.
        $this->register('FR');
        $this->draft($this->iranian(['country' => 'FR']))->assertOk()->assertJsonPath('automatic_tax.status', 'complete')->assertJsonCount(0, 'total_taxes');

        $this->register('IR');
        $this->draft($customer)->assertOk()->assertJsonPath('total_taxes.0.amount', 1000);
    }

    public function test_state_rules_and_registrations_take_precedence_over_country_wide_ones(): void
    {
        $this->register('US');
        $this->rule('US', '5', name: 'Sales tax');
        $this->rule('US', '8.25', 'CA', 'California sales tax');

        $us = fn (string $state) => $this->iranian(['country' => 'US', 'state' => $state]);

        // 8.25% of 10 000, and the country-wide 5% elsewhere.
        $this->draft($us('CA'))->assertOk()->assertJsonPath('total_taxes.0.amount', 825);
        $this->draft($us('ca'))->assertOk()->assertJsonPath('total_taxes.0.amount', 825);
        $this->draft($us('NY'))->assertOk()->assertJsonPath('total_taxes.0.amount', 500);

        // A registration for one state only covers that state.
        TaxRegistration::query()->delete();
        $this->register('US', 'CA');
        $this->draft($us('CA'))->assertOk()->assertJsonPath('total_taxes.0.amount', 825);
        $this->draft($us('NY'))->assertOk()->assertJsonCount(0, 'total_taxes');
    }

    public function test_a_customer_without_a_location_blocks_finalization_until_an_address_is_added(): void
    {
        $this->register();
        $this->rule();
        $customer = $this->makeCustomer();

        $invoice = $this->draft($customer)->assertOk()
            ->assertJsonPath('automatic_tax.status', 'requires_location_inputs')
            ->assertJsonCount(0, 'total_taxes')
            ->json();

        $this->postJson("/v1/invoices/{$invoice['id']}/finalize", [], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'customer_tax_location_invalid')->assertJsonPath('error.param', 'customer');
        $this->assertSame('draft', Invoice::query()->findOrFail($invoice['id'])->status->value);

        $customer->update(['address' => ['country' => 'IR']]);
        $this->postJson("/v1/invoices/{$invoice['id']}/finalize", [], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'open')->assertJsonPath('automatic_tax.status', 'complete')->assertJsonPath('total_taxes.0.amount', 1000)->assertJsonPath('total', 11000);

        // The shipping address wins over the billing address, and a tax exempt customer needs no location.
        $shipped = $this->makeCustomer(['address' => ['country' => 'DE'], 'shipping' => ['name' => 'Home', 'address' => ['country' => 'IR']]]);
        $this->draft($shipped)->assertOk()->assertJsonPath('total_taxes.0.amount', 1000);
        $exempt = $this->makeCustomer(['tax_exempt' => 'exempt']);
        $this->draft($exempt)->assertOk()->assertJsonPath('automatic_tax.status', 'complete')->assertJsonCount(0, 'total_taxes');
    }

    public function test_automatic_tax_can_be_switched_off_on_a_draft(): void
    {
        $this->register();
        $this->rule();
        $invoice = $this->draft($this->iranian())->assertOk()->assertJsonPath('total_taxes.0.amount', 1000)->json();

        $this->postJson("/v1/invoices/{$invoice['id']}", ['automatic_tax' => ['enabled' => 'false']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('automatic_tax.enabled', false)->assertJsonPath('automatic_tax.status', null)->assertJsonCount(0, 'total_taxes')->assertJsonPath('total', 10000);
        $this->postJson("/v1/invoices/{$invoice['id']}", ['automatic_tax' => ['enabled' => 'true']], $this->apiHeaders())->assertOk()->assertJsonPath('total_taxes.0.amount', 1000);
    }

    public function test_subscriptions_tax_every_invoice_and_refuse_a_customer_without_location(): void
    {
        $this->register();
        $this->rule();
        $price = $this->makePrice(['unit_amount' => 3000]);
        $create = fn (Customer $customer) => $this->postJson('/v1/subscriptions', [
            'customer' => $customer->id, 'items' => [['price' => $price->id]], 'automatic_tax' => ['enabled' => 'true'], 'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders());

        $create($this->makeCustomer())->assertStatus(400)->assertJsonPath('error.code', 'customer_tax_location_invalid');
        $this->assertSame(0, Subscription::query()->count());

        $created = $create($this->iranian())->assertOk()->assertJsonPath('automatic_tax.enabled', true)->json();
        $invoice = Invoice::query()->findOrFail($created['latest_invoice']);
        // 3 000 + 10% = 3 300
        $this->assertSame([3000, 300, 3300, 'complete'], [$invoice->subtotal, $invoice->tax, $invoice->total, $invoice->automatic_tax_status]);

        $this->postJson('/v1/invoices/create_preview', ['subscription' => $created['id']], $this->apiHeaders())->assertOk()->assertJsonPath('total_taxes.0.amount', 300);

        $plain = $this->postJson('/v1/subscriptions', ['customer' => $this->iranian()->id, 'items' => [['price' => $price->id]], 'payment_behavior' => 'allow_incomplete'], $this->apiHeaders())->assertOk()->json();
        $this->assertSame(0, Invoice::query()->findOrFail($plain['latest_invoice'])->tax);
        $this->postJson("/v1/subscriptions/{$plain['id']}", ['automatic_tax' => ['enabled' => 'true']], $this->apiHeaders())->assertOk()->assertJsonPath('automatic_tax.enabled', true);
    }

    public function test_a_renewal_without_location_stays_a_draft_and_finalizes_once_the_address_is_back(): void
    {
        $this->register();
        $this->rule();
        $this->travelTo('2026-11-01 00:00:00');
        $customer = $this->iranian();
        $created = $this->postJson('/v1/subscriptions', [
            'customer' => $customer->id, 'items' => [['price' => $this->makePrice(['unit_amount' => 3000])->id]],
            'automatic_tax' => ['enabled' => true], 'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders())->assertOk()->json();
        $this->postJson("/v1/invoices/{$created['latest_invoice']}/pay", ['payment_reference' => 'first'], $this->apiHeaders())->assertOk();

        $customer->update(['address' => null]);
        $this->travelTo('2026-12-01 00:05:00');
        app(BillingEngine::class)->run();

        $subscription = Subscription::query()->findOrFail($created['id']);
        $renewal = Invoice::query()->findOrFail($subscription->latest_invoice_id);
        $this->assertSame('2026-12-01', $subscription->current_period_start->format('Y-m-d'));
        $this->assertSame(['draft', 'requires_location_inputs', 'customer_tax_location_invalid'], [$renewal->status->value, $renewal->automatic_tax_status, $renewal->last_finalization_error['code']]);
        $this->assertSame(1, Event::query()->where('type', 'invoice.finalization_failed')->count());

        // Retried hourly: still blocked, still one event.
        $this->travelTo('2026-12-01 01:10:00');
        app(BillingEngine::class)->run();
        $this->assertSame(['draft', 1], [$renewal->refresh()->status->value, Event::query()->where('type', 'invoice.finalization_failed')->count()]);

        $customer->update(['address' => ['country' => 'IR']]);
        $this->travelTo('2026-12-01 02:20:00');
        app(BillingEngine::class)->run();

        $renewal->refresh();
        $this->assertSame(['open', 300, 3300, null], [$renewal->status->value, $renewal->tax, $renewal->total, $renewal->last_finalization_error]);
    }

    public function test_checkout_collects_an_address_and_taxes_the_first_invoice(): void
    {
        config(['billing.payments.default' => 'fake']); // checkout with a payment due needs a gateway

        $this->register();
        $this->rule();
        $price = $this->makePrice(['unit_amount' => 3000]);
        $session = $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'line_items' => [['price' => $price->id, 'quantity' => 1]], 'success_url' => 'https://shop.example.com/done',
            'automatic_tax' => ['enabled' => 'true'],
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('automatic_tax.enabled', true)
            ->assertJsonPath('automatic_tax.status', null)
            ->assertJsonPath('billing_address_collection', 'required')
            ->json();

        $token = basename(parse_url($session['url'], PHP_URL_PATH));
        $this->post("/c/pay/{$token}", ['email' => 'buyer@example.com', 'address' => ['line1' => 'Valiasr 1', 'city' => 'Tehran', 'country' => 'IR']]);

        $this->getJson("/v1/checkout/sessions/{$session['id']}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'complete')
            ->assertJsonPath('automatic_tax.status', 'complete')
            ->assertJsonPath('total_details.amount_tax', 300)
            ->assertJsonPath('amount_total', 3300);
        $this->assertTrue(Subscription::query()->findOrFail(CheckoutSession::query()->findOrFail($session['id'])->subscription_id)->automatic_tax_enabled);
    }
}
