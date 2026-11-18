<?php

namespace Tests\Feature\Sandbox;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Services\PaymentService;
use App\Billing\Support\BillingContext;
use App\Mail\CustomerNotificationMail;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Test mode is a safe sandbox: payments are simulated, no gateway is contacted, real customers get no email. */
class SandboxPaymentsTest extends TestCase
{
    private function openInvoice(): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
    }

    /** Opens the simulated checkout for $invoice, submits it with $card and follows the return. */
    private function pay(Invoice $invoice, string $card, string $action = 'pay'): Payment
    {
        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()->assertJsonPath('provider', 'sandbox')->json();
        $path = parse_url($payment['redirect_url'], PHP_URL_PATH);
        $this->assertStringStartsWith('/sandbox/pay/', $path);

        // The customer's requests carry no billing context, as in production.
        app(BillingContext::class)->clear();
        $this->get($path)->assertOk()->assertSee('Test card number')->assertSee('4242 4242 4242 4242');
        $return = $this->post($path, ['action' => $action, 'card' => $card])->assertRedirect()->headers->get('Location');
        $this->get(parse_url($return, PHP_URL_PATH))->assertSuccessful();
        app(BillingContext::class)->activate($this->billingAccount(), false);

        return Payment::query()->findOrFail($payment['id']);
    }

    public function test_test_cards_approve_or_decline_hosted_and_automatic_payments_without_any_gateway_call(): void
    {
        Http::fake();
        $invoice = $this->openInvoice();

        $declined = $this->pay($invoice, '4000 0000 0000 0002');
        $this->assertSame([PaymentStatus::Failed, 'card_declined', InvoiceStatus::Open], [$declined->status, $declined->failure_code, $invoice->fresh()->status]);

        $canceled = $this->pay($invoice, '', 'cancel');
        $this->assertSame(PaymentStatus::Canceled, $canceled->status);

        // A real card number is refused before anything is stored.
        $open = $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->json();
        $path = parse_url($open['redirect_url'], PHP_URL_PATH);
        app(BillingContext::class)->clear();
        $this->post($path, ['action' => 'pay', 'card' => '4111 1111 1111 1111'])->assertSessionHasErrors('card');
        app(BillingContext::class)->activate($this->billingAccount(), false);
        $this->assertArrayNotHasKey('sandbox', Payment::query()->find($open['id'])->provider_details ?? []);

        // 0341 pays now and is saved; every later automatic charge of it is declined.
        $paid = $this->pay($invoice, '4000000000000341');
        $this->assertSame([PaymentStatus::Succeeded, InvoiceStatus::Paid], [$paid->status, $invoice->fresh()->status]);
        $method = PaymentMethod::query()->where('customer_id', $invoice->customer_id)->firstOrFail();
        $this->assertSame(['sbx_card_4000000000000341', '0341'], [$method->provider_reference, $method->card['last4']]);

        $renewal = Invoice::query()->where('subscription_id', $this->makeSubscription($invoice->customer, null, ['collection_method' => 'charge_automatically'])->id)->firstOrFail();
        $charge = app(PaymentService::class)->collectOffSession($renewal);
        $this->assertSame([PaymentStatus::Failed, 'card_declined'], [$charge->status, $charge->failure_code]);

        Http::assertNothingSent();
    }

    public function test_a_bank_without_a_sandbox_is_simulated_in_test_mode_and_live_mode_never_simulates(): void
    {
        Http::fake();
        $gateway = $this->postJson('/v1/payment_gateways', ['driver' => 'mellat', 'name' => 'Mellat'], $this->apiHeaders())->assertOk()->json();
        $drivers = collect($this->getJson('/v1/payment_gateways/drivers', $this->apiHeaders())->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['simulated', 'gateway_sandbox'], [$drivers['mellat']['test_mode'], $drivers['stripe']['test_mode']]);

        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription(null, $this->makePrice(['currency' => 'irr', 'unit_amount' => 500000]))->id)->firstOrFail();
        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()
            ->assertJsonPath('provider', 'sandbox')->assertJsonPath('payment_gateway', $gateway['id'])->json();
        $this->assertStringContainsString('/sandbox/pay/', $payment['redirect_url']);
        Http::assertNothingSent();

        // Live mode: credentials are required, the simulator cannot be chosen and its page never shows a live payment.
        app(BillingContext::class)->activate($this->billingAccount(), true);
        $this->postJson('/v1/payment_gateways', ['driver' => 'mellat', 'name' => 'Mellat'], $this->apiHeaders(true))->assertStatus(400);
        $live = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $this->postJson('/v1/payments', ['invoice' => $live->id, 'provider' => 'sandbox'], $this->apiHeaders(true))->assertStatus(400);
        $this->postJson('/v1/payments', ['invoice' => $live->id], $this->apiHeaders(true))->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_test_mode_emails_reach_only_the_team(): void
    {
        Mail::fake();
        User::create(['name' => 'Owner', 'email' => 'Owner@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner]);

        $this->makeSubscription($this->makeCustomer(['email' => 'stranger@example.net']));
        $this->makeSubscription($this->makeCustomer(['email' => 'owner@example.com']));

        Mail::assertSent(CustomerNotificationMail::class, fn ($mail) => $mail->hasTo('owner@example.com'));
        Mail::assertNotSent(CustomerNotificationMail::class, fn ($mail) => $mail->hasTo('stranger@example.net'));
        $this->assertTrue((bool) DB::table('customer_notifications')->where('recipient', 'stranger@example.net')->value('suppressed'));

        $this->inMode(true, fn () => $this->makeSubscription($this->makeCustomer(['email' => 'stranger@example.net'])));
        Mail::assertSent(CustomerNotificationMail::class, fn ($mail) => $mail->hasTo('stranger@example.net'));
    }
}
