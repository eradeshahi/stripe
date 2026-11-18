<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\BillingContext;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

/** Billing never depends on a gateway: none connected (and no platform provider configured) is a normal state. */
class NoGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers.acme' => AcmeDriver::class]);
        Http::preventStrayRequests();
    }

    public function test_renewal_grace_dunning_and_past_due_run_without_any_driver_call_or_log_noise(): void
    {
        Log::spy();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        // An inactive connection still holding the customer's token must not be charged either.
        $gateway = PaymentGateway::create(['driver' => 'acme', 'name' => 'Off', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k'], 'active' => false]);
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer, ['provider' => 'acme', 'payment_gateway_id' => $gateway->id, 'provider_reference' => 'acme_tok_1']);
        $customer->update(['invoice_settings' => ['default_payment_method' => $method->id]]);
        $subscription = $this->makeSubscription($customer, options: ['collection_method' => 'charge_automatically']);
        Invoice::query()->where('subscription_id', $subscription->id)->get()->each(fn (Invoice $i) => $i->isOpen() && app(InvoiceService::class)->markPaid($i, outOfBand: true));

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);

        $this->travel(25)->hours();
        app(BillingEngine::class)->run();
        $this->travel(2)->days();
        app(BillingEngine::class)->run();

        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
        $this->assertGreaterThanOrEqual(2, Event::query()->where('type', 'invoice.payment_requested')->count());
        $this->assertSame(0, Payment::query()->count());
        Http::assertNothingSent();
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');

        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->where('status', InvoiceStatus::Open)->firstOrFail();
        $this->postJson("/v1/invoices/{$renewal->id}/pay", ['payment_reference' => 'bank_transfer_1'], $this->apiHeaders())->assertOk();
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    /** Live mode: test mode always has the sandbox simulator (tests/Feature/Sandbox). */
    public function test_customer_facing_entry_points_explain_how_to_pay_instead_of_offering_a_gateway(): void
    {
        app(BillingContext::class)->activate($this->billingAccount(), true);
        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $headers = $this->apiHeaders(true);

        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $headers)->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => 'pgw_missing'], $headers)
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable')->assertJsonPath('error.param', 'payment_gateway');

        $this->get("/i/{$invoice->hosted_token}")->assertOk()->assertDontSee('/pay"', false)
            ->assertSee(__('Please pay this invoice using the instructions from :name.', ['name' => $this->billingAccount()->name]));

        $portal = $this->postJson('/v1/billing_portal/sessions', ['customer' => $invoice->customer_id], $headers)->assertOk()->json('url');
        $cookie = $this->get(parse_url($portal, PHP_URL_PATH))->assertRedirect()->getCookie('portal_session')->getValue();
        $this->withCookie('portal_session', $cookie)->get('/portal')->assertOk()->assertDontSee(__('Pay now'))->assertSee(__('Pay through :name', ['name' => $this->billingAccount()->name]));

        $price = $this->makePrice();
        $session = ['mode' => 'subscription', 'success_url' => 'https://shop.test/ok', 'line_items' => [['price' => $price->id, 'quantity' => 1]]];
        $this->postJson('/v1/checkout/sessions', $session, $headers)->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson('/v1/checkout/sessions', $session + ['subscription_data' => ['trial_period_days' => 14]], $headers)->assertOk();

        $link = ['line_items' => [['price' => $price->id, 'quantity' => 1]]];
        $this->postJson('/v1/payment_links', $link, $headers)->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson('/v1/payment_links', $link + ['subscription_data' => ['trial_period_days' => 7]], $headers)->assertOk();

        Http::assertNothingSent();
    }

    public function test_the_dashboard_tells_the_merchant_to_report_payments(): void
    {
        $this->actingAs(User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner, 'dashboard_livemode' => true,
        ]));
        app(BillingContext::class)->activate($this->billingAccount(), true);

        $this->get('/dashboard')->assertOk()->assertSee('data-notice="no-payment-gateway"', false);

        PaymentGateway::create(['driver' => 'acme', 'name' => 'Acme', 'credentials' => ['merchant_id' => 'm', 'api_key' => 'k']]);

        $this->get('/dashboard')->assertOk()->assertDontSee('data-notice="no-payment-gateway"', false);
        $this->get('/dashboard/payment-gateways')->assertOk()->assertSee('Acme')->assertSee(url('/webhooks/gateways/'));
    }
}
