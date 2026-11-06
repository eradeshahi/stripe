<?php

namespace Tests\Feature\PaymentLinks;

use App\Billing\Enums\UserRole;
use App\Billing\Services\CheckoutService;
use App\Filament\Resources\PaymentLinks\Pages\ManagePaymentLinks;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\SubscriptionSchedule;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class OneTimeTaxTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
        TaxRegistration::create(['country' => 'IR', 'state' => null, 'active_from' => now()->subDay()]);
        TaxRule::create(['country' => 'IR', 'state' => null, 'percentage' => '10', 'display_name' => 'VAT', 'tax_type' => 'vat', 'active' => true]);
    }

    private function oneTime(int $amount, array $extra = []): Price
    {
        return $this->makePrice($extra + ['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'unit_amount' => $amount]);
    }

    /** @param  array<string, mixed>  $params */
    private function openSession(array $params): CheckoutSession
    {
        $id = $this->postJson('/v1/checkout/sessions', $params + ['mode' => 'payment', 'success_url' => 'https://shop.example.com/done'], $this->apiHeaders())->assertOk()->json('id');

        return CheckoutSession::query()->findOrFail($id);
    }

    private function pay(CheckoutSession $session, array $input = []): CheckoutSession
    {
        $this->post('/c/pay/'.$session->secret, $input + ['email' => 'buyer@example.com'])->assertRedirect();

        return $session->refresh();
    }

    private function iranian(array $extra = []): Customer
    {
        return $this->makeCustomer($extra + ['address' => ['country' => 'IR', 'city' => 'Tehran', 'line1' => 'Valiasr 1']]);
    }

    public function test_payment_mode_checkout_adds_automatic_tax_per_item(): void
    {
        $price = $this->oneTime(5000);
        $session = $this->openSession(['customer' => $this->iranian()->id, 'line_items' => [['price' => $price->id, 'quantity' => 2]], 'automatic_tax' => ['enabled' => true]]);

        $this->pay($session);

        // 2 x 5000 = 10000, 10% exclusive VAT = 1000.
        $invoice = Invoice::query()->sole();
        $this->assertSame([10000, 1000, 11000], [$invoice->subtotal, $invoice->tax, $invoice->total]);
        $this->getJson("/v1/checkout/sessions/{$session->id}?expand[]=line_items", $this->apiHeaders())
            ->assertJsonPath('automatic_tax.status', 'complete')
            ->assertJsonPath('total_details.amount_tax', 1000)
            ->assertJsonPath('amount_total', 11000)
            ->assertJsonPath('line_items.data.0.amount_tax', 1000)
            ->assertJsonPath('line_items.data.0.amount_total', 11000);
    }

    public function test_a_guest_buyer_is_asked_for_an_address_and_inclusive_prices_keep_their_total(): void
    {
        $price = $this->oneTime(11000, ['currency_options' => null, 'tax_behavior' => 'inclusive']);
        $session = $this->openSession(['line_items' => [['price' => $price->id]], 'automatic_tax' => ['enabled' => true], 'billing_address_collection' => 'auto']);
        $this->assertSame('required', $session->billing_address_collection);

        $this->pay($session, ['address' => ['line1' => 'Valiasr 1', 'city' => 'Tehran', 'country' => 'IR']]);

        // 11000 including 10% VAT: 10000 net + 1000 tax; nothing is added on top.
        $invoice = Invoice::query()->sole();
        $this->assertSame([11000, 11000], [$invoice->subtotal, $invoice->total]);
        $this->getJson("/v1/checkout/sessions/{$session->id}?expand[]=line_items", $this->apiHeaders())
            ->assertJsonPath('total_details.amount_tax', 1000)
            ->assertJsonPath('line_items.data.0.amount_tax', 1000)
            ->assertJsonPath('line_items.data.0.amount_total', 11000);
    }

    public function test_tax_exempt_customers_and_unregistered_countries_pay_no_tax(): void
    {
        $price = $this->oneTime(5000);
        $exempt = $this->openSession(['customer' => $this->iranian(['tax_exempt' => 'exempt'])->id, 'line_items' => [['price' => $price->id]], 'automatic_tax' => ['enabled' => true]]);
        $abroad = $this->openSession(['customer' => $this->makeCustomer(['address' => ['country' => 'DE', 'city' => 'Berlin', 'line1' => 'A 1']])->id, 'line_items' => [['price' => $price->id]], 'automatic_tax' => ['enabled' => true]]);

        $this->assertSame(['exempt', 5000, 0], [$this->pay($exempt)->customer_details['tax_exempt'], $exempt->amount_total, $exempt->amount_tax]);
        $this->assertSame([5000, 0], [$this->pay($abroad)->amount_total, $abroad->amount_tax]);
    }

    public function test_manual_tax_rates_apply_to_their_item_only(): void
    {
        $vat = $this->postJson('/v1/tax_rates', ['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false], $this->apiHeaders())->assertOk()->json('id');
        $taxed = $this->oneTime(1500);
        $plain = $this->oneTime(1000);
        $session = $this->openSession(['line_items' => [['price' => $taxed->id, 'quantity' => 2, 'tax_rates' => [$vat]], ['price' => $plain->id]]]);

        $this->pay($session);

        // 3000 at 20% = 600 on the first item; 1000 untaxed.
        $this->assertSame([4000, 4600, 600], [$session->amount_subtotal, $session->amount_total, $session->amount_tax]);
        $items = $session->items()->get()->keyBy('price_id');
        $this->assertSame([600, 3600, 0, 1000], [$items[$taxed->id]->amount_tax, $items[$taxed->id]->amount_total, $items[$plain->id]->amount_tax, $items[$plain->id]->amount_total]);

        $this->postJson('/v1/checkout/sessions', [
            'mode' => 'payment', 'success_url' => 'https://shop.example.com/done', 'automatic_tax' => ['enabled' => true],
            'line_items' => [['price' => $taxed->id, 'tax_rates' => [$vat]]],
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'line_items');
        $this->postJson('/v1/checkout/sessions', [
            'mode' => 'payment', 'success_url' => 'https://shop.example.com/done', 'line_items' => [['price' => $taxed->id, 'tax_rates' => ['txr_missing']]],
        ], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'tax_rates');
    }

    public function test_a_one_time_payment_link_taxes_the_buyer_automatically(): void
    {
        $price = $this->oneTime(2000);
        $id = $this->postJson('/v1/payment_links', ['line_items' => [['price' => $price->id, 'quantity' => 3]], 'automatic_tax' => ['enabled' => 'true']], $this->apiHeaders())
            ->assertOk()->assertJsonPath('automatic_tax.enabled', true)->json('id');
        $link = PaymentLink::query()->findOrFail($id);

        $location = $this->get($link->url())->assertRedirect()->headers->get('Location');
        $session = CheckoutSession::query()->sole();
        $this->assertSame(['required', true], [$session->billing_address_collection, $session->automatic_tax_enabled]);
        $this->post($location, ['email' => 'buyer@example.com', 'address' => ['line1' => 'Valiasr 1', 'city' => 'Tehran', 'country' => 'IR']]);

        // 3 x 2000 = 6000 + 600 VAT.
        $session->refresh();
        $this->assertSame([6000, 600, 6600, 'complete'], [$session->amount_subtotal, $session->amount_tax, $session->amount_total, $session->status]);
        $this->assertSame(6600, Invoice::query()->sole()->total);

        $this->postJson("/v1/payment_links/{$id}", ['automatic_tax' => ['enabled' => 'false']], $this->apiHeaders())->assertOk()->assertJsonPath('automatic_tax.enabled', false);
    }

    public function test_the_dashboard_form_offers_one_time_prices_with_customer_creation(): void
    {
        $user = User::create(['name' => 'Tester', 'email' => 'admin@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin]);
        $this->actingAs($user);
        $oneTime = $this->oneTime(2500);
        $recurring = $this->makePrice();

        Livewire::test(ManagePaymentLinks::class)
            ->mountAction('create')
            ->fillForm(['line_items' => [['price' => $oneTime->id, 'quantity' => 1]], 'customer_creation' => 'always', 'automatic_tax' => true, 'after_completion_type' => 'hosted_confirmation'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $link = PaymentLink::query()->sole();
        $this->assertSame(['always', true, null], [$link->customer_creation, $link->automatic_tax_enabled, $link->subscription_data]);
        $this->assertSame('payment', app(CheckoutService::class)->modeFor([['price' => $oneTime->id]]));

        // The recurring flow keeps its trial and ignores customer_creation.
        Livewire::test(ManagePaymentLinks::class)
            ->mountAction('create')
            ->fillForm(['line_items' => [['price' => $recurring->id, 'quantity' => 1]], 'trial_period_days' => 7, 'after_completion_type' => 'hosted_confirmation'])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $subscription = PaymentLink::query()->where('id', '!=', $link->id)->sole();
        $this->assertSame([7, false], [$subscription->subscription_data['trial_period_days'], $subscription->automatic_tax_enabled]);
    }

    public function test_a_currency_option_a_schedule_phase_relies_on_cannot_be_removed(): void
    {
        $option = fn (int $amount) => ['eur' => ['unit_amount' => $amount, 'tax_behavior' => 'unspecified']];
        $basic = $this->makePrice(['unit_amount' => 1000, 'currency_options' => $option(900)]);
        $pro = $this->makePrice(['unit_amount' => 2500, 'currency_options' => $option(2200)]);
        $setup = $this->oneTime(500, ['currency_options' => $option(450)]);

        $id = $this->postJson('/v1/subscription_schedules', [
            'customer' => $this->makeCustomer()->id,
            'phases' => [
                ['currency' => 'eur', 'items' => [['price' => $basic->id]], 'iterations' => 1],
                ['items' => [['price' => $pro->id]], 'add_invoice_items' => [['price' => $setup->id]], 'iterations' => 1],
            ],
            'default_settings' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 7]],
        ], $this->apiHeaders())->assertOk()->json('id');

        foreach ([$pro, $setup] as $future) {
            $this->postJson("/v1/prices/{$future->id}", ['currency_options' => ['eur' => '']], $this->apiHeaders())
                ->assertStatus(400)->assertJsonPath('error.param', 'currency_options[eur]');
        }

        $this->postJson("/v1/subscription_schedules/{$id}/cancel", [], $this->apiHeaders())->assertOk();
        $this->assertSame('canceled', SubscriptionSchedule::query()->findOrFail($id)->status);
        foreach ([$pro, $setup] as $future) {
            $this->postJson("/v1/prices/{$future->id}", ['currency_options' => ['eur' => '']], $this->apiHeaders())->assertOk();
        }
    }
}
