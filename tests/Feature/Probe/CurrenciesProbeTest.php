<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\UserRole;
use App\Billing\Services\PortalConfigurationService;
use App\Billing\Support\Money;
use App\Filament\Resources\CheckoutSessions\Pages\ManageCheckoutSessions;
use App\Filament\Resources\PortalConfigurations\Pages\ManagePortalConfigurations;
use App\Filament\Resources\PortalConfigurations\PortalConfigurationResource;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CurrenciesProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sessions and links that take a payment now need a gateway (docs/features/payment-gateways.md).
        config(['billing.payments.default' => 'fake']);
    }

    private function actAsOwner(): void
    {
        $this->actingAs(User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]));
    }

    public function test_price_accepts_a_realistic_high_denomination_unit_amount(): void
    {
        // 5,000,000.00 IRR (a few dollars) a month; invoice items already accept up to 999999999999.
        $this->postJson('/v1/prices', [
            'product' => $this->makeProduct()->id, 'currency' => 'irr', 'unit_amount' => 500000000, 'recurring' => ['interval' => 'month'],
        ], $this->apiHeaders())->assertOk()->assertJsonPath('unit_amount', 500000000);
    }

    public function test_amount_off_coupon_on_a_large_invoice_does_not_overflow(): void
    {
        $customer = $this->makeCustomer(['currency' => 'irr']);
        $this->postJson('/v1/coupons', ['id' => 'irr10m', 'amount_off' => 1000000000, 'currency' => 'irr', 'duration' => 'forever'], $this->apiHeaders())->assertOk();
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 100000000000, 'currency' => 'irr'], $this->apiHeaders())->assertOk();

        $this->postJson('/v1/invoices', [
            'customer' => $customer->id, 'discounts' => [['coupon' => 'irr10m']], 'pending_invoice_items_behavior' => 'include',
        ], $this->apiHeaders())->assertOk()->assertJsonPath('total', 99000000000);
    }

    public function test_invoice_preview_rejects_a_price_in_another_currency_than_the_customer(): void
    {
        $customer = $this->makeCustomer(['currency' => 'jpy']);
        $usd = $this->makePrice(['currency' => 'usd', 'unit_amount' => 1000]);

        $this->postJson('/v1/invoices/create_preview', [
            'customer' => $customer->id, 'subscription_details' => ['items' => [['price' => $usd->id]]],
        ], $this->apiHeaders())->assertStatus(400);
    }

    public function test_checkout_session_for_a_customer_billed_in_another_currency_is_rejected(): void
    {
        $customer = $this->makeCustomer(['currency' => 'jpy']);

        $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'customer' => $customer->id, 'success_url' => 'https://shop.example.com/done',
            'line_items' => [['price' => $this->makePrice(['currency' => 'usd'])->id, 'quantity' => 1]],
        ], $this->apiHeaders())->assertStatus(400);
    }

    public function test_dashboard_checkout_sessions_show_zero_decimal_totals_unscaled(): void
    {
        $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'success_url' => 'https://shop.example.com/done',
            'line_items' => [['price' => $this->makePrice(['currency' => 'jpy', 'unit_amount' => 5000])->id, 'quantity' => 1]],
        ], $this->apiHeaders())->assertOk()->assertJsonPath('amount_total', 5000);
        $this->actAsOwner();

        Livewire::test(ManageCheckoutSessions::class)->assertSee('5,000 JPY')->assertDontSee('50.00 JPY');
    }

    public function test_dashboard_portal_configuration_with_plan_products_can_be_edited(): void
    {
        $price = $this->makePrice();
        $config = app(PortalConfigurationService::class)->update(app(PortalConfigurationService::class)->default(), ['features' => ['subscription_update' => [
            'enabled' => true, 'default_allowed_updates' => ['price'], 'products' => [['product' => $price->product_id, 'prices' => [$price->id]]],
        ]]]);
        $this->actAsOwner();

        Livewire::test(ManagePortalConfigurations::class)->mountTableAction('edit', $config)->assertMountedActionModalSee('10.00 USD per month');
    }

    public function test_dashboard_portal_price_choices_show_zero_decimal_amounts_unscaled(): void
    {
        $price = $this->makePrice(['currency' => 'jpy', 'unit_amount' => 5000]);

        $options = (new \ReflectionMethod(PortalConfigurationResource::class, 'priceOptions'))->invoke(null, $price->product_id);

        $this->assertStringContainsString('5,000', $options[$price->id]);
    }

    public function test_three_decimal_currency_amounts_are_formatted_in_thousandths(): void
    {
        // 1500 fils = 1.500 KWD (ISO 4217 minor unit is 1/1000).
        $this->assertSame('1.500 KWD', Money::format(1500, 'kwd'));
    }
}
