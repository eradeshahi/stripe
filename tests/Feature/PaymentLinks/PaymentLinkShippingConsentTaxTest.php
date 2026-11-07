<?php

namespace Tests\Feature\PaymentLinks;

use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentLink;
use App\Models\TaxRate;
use Tests\TestCase;

class PaymentLinkShippingConsentTaxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    /** @param  array<string, mixed>  $params */
    private function createLink(array $params = [])
    {
        return $this->postJson('/v1/payment_links', $params + ['line_items' => [['price' => $this->makePrice()->id]]], $this->apiHeaders());
    }

    private function openSession(string $linkId): string
    {
        $url = PaymentLink::query()->findOrFail($linkId)->url();

        return basename(parse_url($this->get($url)->assertRedirect()->headers->get('Location'), PHP_URL_PATH));
    }

    public function test_shipping_address_is_collected_for_allowed_countries_and_stored(): void
    {
        $id = $this->createLink([
            'shipping_address_collection' => ['allowed_countries' => ['ir', 'DE', 'ir']],
            'custom_text' => ['shipping_address' => ['message' => 'We ship <i>fast</i>']],
        ])->assertOk()->assertJsonPath('shipping_address_collection.allowed_countries', ['IR', 'DE'])
            ->assertJsonPath('custom_text.shipping_address.message', 'We ship <i>fast</i>')->json('id');
        $token = $this->openSession($id);

        $this->get("/c/pay/{$token}")->assertOk()->assertSee('name="shipping[address][country]"', false)
            ->assertSee('value="IR"', false)->assertDontSee('value="FR"', false)->assertSee('We ship &lt;i&gt;fast&lt;/i&gt;', false);

        $address = ['line1' => 'Valiasr 1', 'city' => 'Tehran', 'postal_code' => '1234', 'country' => 'fr'];
        $this->post("/c/pay/{$token}", ['email' => 'a@example.com'])->assertRedirect("/c/pay/{$token}");
        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'shipping' => ['name' => 'Sara', 'address' => $address]])->assertRedirect("/c/pay/{$token}");
        $this->assertSame(0, Customer::query()->count());

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'shipping' => ['name' => 'Sara', 'address' => ['country' => 'ir'] + $address]])->assertRedirect();

        $expected = ['city' => 'Tehran', 'country' => 'IR', 'line1' => 'Valiasr 1', 'line2' => null, 'postal_code' => '1234', 'state' => null];
        $this->assertEquals(['name' => 'Sara', 'address' => $expected], array_intersect_key(Customer::query()->sole()->shipping, ['name' => 1, 'address' => 1]));
        $this->getJson('/v1/checkout/sessions/'.CheckoutSession::query()->sole()->id, $this->apiHeaders())
            ->assertJsonPath('shipping_details.name', 'Sara')->assertJsonPath('shipping_details.address.country', 'IR')
            ->assertJsonPath('collected_information.shipping_details.address.city', 'Tehran')
            ->assertJsonPath('shipping_address_collection.allowed_countries', ['IR', 'DE']);

        $this->createLink(['shipping_address_collection' => ['allowed_countries' => ['ZZ']]])->assertStatus(400)
            ->assertJsonPath('error.param', 'shipping_address_collection.allowed_countries.0');
        $this->createLink(['shipping_address_collection' => ['allowed_countries' => []]])->assertStatus(400);

        // Removing the collection is refused while its text is set, then allowed together with removing it.
        $this->postJson("/v1/payment_links/{$id}", ['shipping_address_collection' => ''], $this->apiHeaders())->assertStatus(400)
            ->assertJsonPath('error.param', 'custom_text[shipping_address]');
        $this->postJson("/v1/payment_links/{$id}", ['shipping_address_collection' => '', 'custom_text' => ['shipping_address' => '']], $this->apiHeaders())
            ->assertOk()->assertJsonPath('shipping_address_collection', null);
    }

    public function test_terms_of_service_consent_is_required_and_recorded(): void
    {
        $this->createLink(['consent_collection' => ['terms_of_service' => 'required']])->assertStatus(400)
            ->assertJsonPath('error.param', 'consent_collection[terms_of_service]');
        $this->createLink(['consent_collection' => ['promotions' => 'auto']])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unsupported');

        $this->billingAccount()->forceFill(['settings' => ['terms_of_service_url' => 'https://shop.example.com/terms']])->save();
        $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'success_url' => 'https://shop.example.com/done', 'line_items' => [['price' => $this->makePrice()->id]],
            'consent_collection' => ['terms_of_service' => 'required'], 'shipping_address_collection' => ['allowed_countries' => ['us']],
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('consent_collection.terms_of_service', 'required')->assertJsonPath('shipping_address_collection.allowed_countries', ['US']);
        $id = $this->createLink(['consent_collection' => ['terms_of_service' => 'required']])->assertOk()
            ->assertJsonPath('consent_collection.terms_of_service', 'required')->assertJsonPath('custom_text.terms_of_service_acceptance', null)->json('id');
        $token = $this->openSession($id);

        $this->get("/c/pay/{$token}")->assertOk()->assertSee('name="terms_of_service"', false)
            ->assertSee('href="https://shop.example.com/terms"', false)->assertSee('I agree to the terms of service of Acme.');
        $this->post("/c/pay/{$token}", ['email' => 'a@example.com'])->assertRedirect("/c/pay/{$token}");
        $this->assertSame(0, Customer::query()->count());

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com', 'terms_of_service' => '1'])->assertRedirect();
        $this->assertSame(1, Customer::query()->count());
        $this->getJson('/v1/checkout/sessions/'.CheckoutSession::query()->where('payment_link_id', $id)->sole()->id, $this->apiHeaders())
            ->assertJsonPath('consent.terms_of_service', 'accepted')->assertJsonPath('consent_collection.terms_of_service', 'required');

        $this->postJson("/v1/payment_links/{$id}", ['custom_text' => ['terms_of_service_acceptance' => ['message' => 'I accept the <rules>']]], $this->apiHeaders())
            ->assertOk()->assertJsonPath('custom_text.terms_of_service_acceptance.message', 'I accept the <rules>');
        $this->get('/c/pay/'.$this->openSession($id))->assertSee('I accept the &lt;rules&gt;', false);
        $this->postJson("/v1/payment_links/{$id}", ['consent_collection' => ['terms_of_service' => 'none']], $this->apiHeaders())->assertStatus(400)
            ->assertJsonPath('error.param', 'custom_text[terms_of_service_acceptance]');
    }

    public function test_link_item_tax_rates_are_estimated_and_applied_like_invoice_tax_rates(): void
    {
        $vat = TaxRate::create(['display_name' => 'VAT', 'percentage' => '20', 'inclusive' => false]);
        $price = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'unit_amount' => 1500]);

        $id = $this->createLink(['line_items' => [['price' => $price->id, 'quantity' => 2, 'tax_rates' => [$vat->id]]]])->assertOk()->json('id');
        $this->getJson("/v1/payment_links/{$id}/line_items", $this->apiHeaders())->assertJsonPath('data.0.tax_rates', [$vat->id]);
        $token = $this->openSession($id);

        // The open session already shows the tax that completion charges: 3000 at 20% = 600.
        $session = CheckoutSession::query()->sole();
        $this->assertSame([3000, 600, 3600], [$session->amount_subtotal, $session->amount_tax, $session->amount_total]);
        $this->get("/c/pay/{$token}")->assertSee('36.00 USD');

        $this->post("/c/pay/{$token}", ['email' => 'a@example.com'])->assertRedirect();
        $invoice = Invoice::query()->sole();
        $this->assertSame([600, 3600], [(int) array_sum(array_column($invoice->total_taxes, 'amount')), $invoice->total]);
        $this->assertSame([600, 3600], [$session->refresh()->amount_tax, $session->amount_total]);

        $itemId = PaymentLink::query()->findOrFail($id)->items()->sole()->id;
        $this->postJson("/v1/payment_links/{$id}", ['automatic_tax' => ['enabled' => true]], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'line_items');
        $this->postJson("/v1/payment_links/{$id}", ['line_items' => [['id' => $itemId, 'tax_rates' => '']]], $this->apiHeaders())
            ->assertOk();
        $this->getJson("/v1/payment_links/{$id}/line_items", $this->apiHeaders())->assertJsonPath('data.0.tax_rates', []);

        $vat->update(['active' => false]);
        $this->createLink(['line_items' => [['price' => $price->id, 'tax_rates' => [$vat->id]]]])->assertStatus(400)->assertJsonPath('error.param', 'tax_rates');
    }

    public function test_a_subscription_session_estimates_inclusive_tax_rates(): void
    {
        $inclusive = TaxRate::create(['display_name' => 'GST', 'percentage' => '10', 'inclusive' => true]);
        $price = $this->makePrice(['unit_amount' => 1100]);

        $id = $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'success_url' => 'https://shop.example.com/done', 'customer' => $this->makeCustomer()->id,
            'line_items' => [['price' => $price->id, 'tax_rates' => [$inclusive->id]]],
        ], $this->apiHeaders())->assertOk()->assertJsonPath('total_details.amount_tax', 100)->assertJsonPath('amount_total', 1100)->json('id');

        $session = CheckoutSession::query()->findOrFail($id);
        $this->post('/c/pay/'.$session->secret)->assertRedirect();
        $this->assertSame([100, 1100], [$session->refresh()->amount_tax, $session->amount_total]);
    }
}
