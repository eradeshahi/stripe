<?php

namespace Tests\Feature\PaymentMethods;

use App\Billing\Enums\UserRole;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\PaymentMethodsRelationManager;
use App\Models\Customer;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentMethodScreensTest extends TestCase
{
    private function openPortal(Customer $customer, array $params = []): string
    {
        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id] + $params, $this->apiHeaders())->assertOk()->json();

        return $this->get($session['url'])->assertRedirect()->getCookie('portal_session')->getValue();
    }

    /** @return array{Customer, PaymentMethod, PaymentMethod} */
    private function customerWithMethods(): array
    {
        $customer = $this->makeCustomer();
        $first = $this->makePaymentMethod($customer, ['type' => 'card', 'provider_reference' => 'secret_tok_1', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 3, 'exp_year' => 2031]]);
        $second = $this->makePaymentMethod($customer, ['provider' => 'bank_x']);
        $customer->update(['invoice_settings' => ['default_payment_method' => $first->id]]);

        return [$customer, $first, $second];
    }

    public function test_portal_lists_methods_without_tokens_and_sets_the_default_only_when_enabled(): void
    {
        [$customer, $first, $second] = $this->customerWithMethods();
        $subscription = $this->makeSubscription($customer, options: ['default_payment_method' => $first->id]);

        $cookie = $this->openPortal($customer);
        $this->withCookie('portal_session', $cookie)->get('/portal')->assertOk()
            ->assertSee('Visa ending 4242')->assertSee('expires 03/2031')->assertDontSee('secret_tok_1')->assertDontSee('Make default');
        $this->withCookie('portal_session', $cookie)->post("/portal/payment_methods/{$second->id}/default")->assertRedirect('/portal')->assertSessionHas('error');
        $this->assertSame($first->id, $customer->refresh()->invoiceSettings()['default_payment_method']);

        $configuration = $this->postJson('/v1/billing_portal/configurations', ['features' => ['payment_method_update' => ['enabled' => true]]], $this->apiHeaders())->assertOk()->json('id');
        $cookie = $this->openPortal($customer, ['configuration' => $configuration]);
        $this->withCookie('portal_session', $cookie)->get('/portal')->assertSee('Make default');
        $this->withCookie('portal_session', $cookie)->post("/portal/payment_methods/{$second->id}/default")->assertRedirect('/portal')->assertSessionHas('status');

        $this->assertSame($second->id, $customer->refresh()->invoiceSettings()['default_payment_method']);
        $this->assertSame($second->id, $subscription->refresh()->default_payment_method);

        $stranger = $this->makePaymentMethod($this->makeCustomer(['email' => 'o@example.com']));
        $this->withCookie('portal_session', $cookie)->post("/portal/payment_methods/{$stranger->id}/default")->assertRedirect('/portal')->assertSessionHas('error');
        $this->assertSame($second->id, $customer->refresh()->invoiceSettings()['default_payment_method']);
    }

    public function test_dashboard_lists_sets_default_and_detaches_for_admins_only(): void
    {
        [$customer, $first, $second] = $this->customerWithMethods();
        $this->actingAs(User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin]));

        $this->get('/dashboard/customers/'.$customer->id)->assertOk()->assertSee('Payment methods');

        $page = fn () => Livewire::test(PaymentMethodsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class]);

        $gateway = PaymentGateway::create(['driver' => 'stripe', 'name' => 'Stripe EU', 'credentials' => ['secret_key' => 'sk_test_51Key']]);
        $first->update(['payment_gateway_id' => $gateway->id, 'origin' => 'gateway']);
        // Where each method came from: connection, origin, the gateway token (copyable) and the card.
        $page()->assertSee('Stripe EU')->assertSee('Added at the gateway')->assertSee('secret_tok_1')->assertSee('Visa')->assertSee('4242')->assertSee('03/2031');

        $page()->assertCanSeeTableRecords([$first, $second])
            ->assertTableActionHidden('setDefault', $first)
            ->callTableAction('setDefault', $second);
        $this->assertSame($second->id, $customer->refresh()->invoiceSettings()['default_payment_method']);

        $page()->callTableAction('detach', $second);
        $this->assertNull($customer->refresh()->invoiceSettings()['default_payment_method']);
        $this->assertNotNull($second->refresh()->detached_at);
        $page()->assertCanNotSeeTableRecords([$second]);

        $this->actingAs(User::create(['name' => 'V', 'email' => 'v@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Viewer]));
        $page()->assertCanSeeTableRecords([$first])->assertTableActionHidden('detach', $first);
    }
}
