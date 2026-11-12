<?php

namespace Tests\Feature\PaymentMethods;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Payments\CallbackGuard;
use App\Billing\Payments\Providers\FakeProvider;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\PaymentMethodService;
use App\Billing\Services\PaymentService;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentMethodCollectionTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
        FakeProvider::$nextOutcome = PaymentStatus::Succeeded;
        config([
            'billing.payments.default' => 'external',
            'billing.payments.providers.external.endpoint' => 'https://gateway.test',
            'billing.payments.providers.external.webhook_secret' => 'ext_secret',
            'billing.payments.providers.fake.webhook_secret' => 'fake_secret',
        ]);
    }

    private function renewalDue(Customer $customer, array $options = []): Subscription
    {
        $subscription = $this->makeSubscription($customer, options: $options + ['collection_method' => 'charge_automatically', 'payment_behavior' => 'allow_incomplete']);
        Invoice::query()->where('subscription_id', $subscription->id)->get()->each(fn (Invoice $i) => $i->isOpen() && app(InvoiceService::class)->markPaid($i, outOfBand: true));

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        return $subscription->refresh();
    }

    private function renewalInvoice(Subscription $subscription): Invoice
    {
        return Invoice::query()->where('subscription_id', $subscription->id)->where('billing_reason', BillingReason::SubscriptionCycle)->firstOrFail();
    }

    private function sendCallback(array $body, string $provider = 'external', string $secret = 'ext_secret')
    {
        $raw = json_encode($body);
        $timestamp = now()->getTimestamp();
        $headers = ['X-Timestamp' => (string) $timestamp, 'X-Signature' => CallbackGuard::sign($raw, $secret, $timestamp), 'Content-Type' => 'application/json', 'Accept' => 'application/json'];

        return $this->call('POST', "/webhooks/payments/{$provider}", [], [], [], $this->transformHeadersToServerVars($headers), $raw);
    }

    public function test_the_external_gateway_charges_the_default_token_and_a_pending_charge_settles_by_callback(): void
    {
        Http::fake(['gateway.test/charges' => Http::response(['reference' => 'ch_1', 'status' => 'pending'])]);
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer, ['provider_reference' => 'mandate_42']);
        $customer->update(['invoice_settings' => ['default_payment_method' => $method->id]]);

        $subscription = $this->renewalDue($customer);
        $invoice = $this->renewalInvoice($subscription);
        $payment = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();

        Http::assertSent(fn ($request) => $request->url() === 'https://gateway.test/charges'
            && $request['payment_method'] === 'mandate_42' && $request['payment_method_id'] === $method->id
            && $request['amount'] === 1000 && $request['payment_id'] === $payment->id);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame($method->id, $payment->payment_method_id);
        $this->assertSame('ch_1', $payment->provider_reference);
        $this->assertSame(InvoiceStatus::Open, $invoice->status);

        // A charge the gateway still has in flight is not repeated by later engine runs, nor paid again by the customer.
        $this->travelTo(now()->addHours(7));
        app(BillingEngine::class)->run();
        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertStatus(409)->assertJsonPath('error.code', 'state_conflict');
        Http::assertSentCount(1);

        $this->sendCallback(['callback_id' => 'cb1', 'payment_id' => $payment->id, 'status' => 'succeeded', 'amount' => 1000, 'currency' => 'usd'])->assertOk();

        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
    }

    public function test_a_charge_still_pending_after_72_hours_is_canceled_and_charged_again(): void
    {
        Http::fakeSequence('gateway.test/charges')->push(['reference' => 'ch_1', 'status' => 'pending'])->push(['reference' => 'ch_2', 'status' => 'succeeded']);
        $customer = $this->makeCustomer();
        $customer->update(['invoice_settings' => ['default_payment_method' => $this->makePaymentMethod($customer)->id]]);
        $invoice = $this->renewalInvoice($this->renewalDue($customer));
        $first = Payment::query()->where('invoice_id', $invoice->id)->firstOrFail();

        $this->assertSame($first->id, app(PaymentService::class)->collectOffSession($invoice)->id);

        $this->travelTo(now()->addHours(73));
        $second = app(PaymentService::class)->collectOffSession($invoice->refresh());

        $this->assertSame(PaymentStatus::Canceled, $first->refresh()->status);
        $this->assertSame([PaymentStatus::Succeeded, 1000], [$second->status, $second->amount]);
        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        Http::assertSentCount(2);
    }

    public function test_a_declined_charge_goes_into_dunning_and_the_subscription_default_wins(): void
    {
        Http::fake(['gateway.test/charges' => Http::response(['status' => 'failed', 'failure_code' => 'insufficient_funds', 'failure_message' => 'No funds'], 402)]);
        $customer = $this->makeCustomer();
        $customerDefault = $this->makePaymentMethod($customer, ['provider_reference' => 'customer_tok']);
        $subscriptionDefault = $this->makePaymentMethod($customer, ['provider_reference' => 'sub_tok']);
        $customer->update(['invoice_settings' => ['default_payment_method' => $customerDefault->id]]);

        $subscription = $this->renewalDue($customer, ['default_payment_method' => $subscriptionDefault->id]);
        $invoice = $this->renewalInvoice($subscription);

        Http::assertSent(fn ($request) => $request['payment_method'] === 'sub_tok');
        $this->assertSame(InvoiceStatus::Open, $invoice->status);
        $this->assertSame('insufficient_funds', $invoice->last_payment_error['code']);
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->refresh()->status);
    }

    public function test_without_a_token_the_engine_leaves_the_invoice_to_merchant_payment_reports(): void
    {
        Http::fake();
        $customer = $this->makeCustomer();
        $this->makePaymentMethod($customer, ['provider' => 'other_bank']);
        $customer->update(['invoice_settings' => ['default_payment_method' => $customer->paymentMethods()->first()->id]]);

        $subscription = $this->renewalDue($customer);

        Http::assertNothingSent();
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame(InvoiceStatus::Open, $this->renewalInvoice($subscription)->status);
    }

    public function test_the_fake_provider_receives_the_resolved_method(): void
    {
        config(['billing.payments.default' => 'fake']);
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer, ['provider' => 'fake', 'provider_reference' => 'tok_decline_1']);

        $subscription = $this->renewalDue($customer, ['default_payment_method' => $method->id]);

        $payment = Payment::query()->where('invoice_id', $this->renewalInvoice($subscription)->id)->firstOrFail();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame($method->id, $payment->payment_method_id);
        $this->assertSame($method->id, $this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->json('payment_method'));
    }

    public function test_trial_end_uses_real_attached_payment_methods(): void
    {
        $price = $this->makePrice();
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer);
        $trial = ['trial_period_days' => 3, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]];

        $with = $this->makeSubscription($customer, [['price' => $price->id]], $trial + ['default_payment_method' => $method->id]);
        $without = $this->makeSubscription($this->makeCustomer(['email' => 'b@example.com']), [['price' => $price->id]], $trial);

        $this->travelTo($this->start->addDays(3)->addMinute());
        app(BillingEngine::class)->run();

        $this->assertSame(SubscriptionStatus::Active, $with->refresh()->status);
        $this->assertSame(SubscriptionStatus::Canceled, $without->refresh()->status);
    }

    public function test_a_successful_callback_with_a_reusable_token_attaches_a_payment_method(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        $invoice = Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();
        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'fake'], $this->apiHeaders())->assertOk()->json();

        $details = ['type' => 'card', 'token' => 'tok_reusable', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 1, 'exp_year' => 2031, 'funding' => 'credit'], 'billing_details' => ['name' => 'Jenny', 'address' => ['country' => 'US', 'district' => 'x'], 'tax_id' => 'x']];
        $this->sendCallback(['callback_id' => 'cb1', 'payment_id' => $payment['id'], 'status' => 'succeeded', 'amount' => $invoice->amount_remaining, 'currency' => 'usd', 'payment_method_details' => $details], 'fake', 'fake_secret')->assertOk();

        $method = $customer->paymentMethods()->firstOrFail();
        $this->assertSame(['tok_reusable', 'fake', 'card', 'checkout'], [$method->provider_reference, $method->provider, $method->type, $method->origin]);
        $this->assertEquals([['brand' => 'visa', 'last4' => '4242', 'exp_month' => 1, 'exp_year' => 2031], ['name' => 'Jenny', 'address' => ['country' => 'US']]], [$method->card, $method->billing_details]);
        $this->assertSame($method->id, $customer->refresh()->invoiceSettings()['default_payment_method']);
        $this->assertSame($method->id, $subscription->refresh()->default_payment_method);
        $this->assertSame($method->id, Payment::query()->findOrFail($payment['id'])->payment_method_id);
        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
    }

    public function test_a_bad_or_foreign_token_never_fails_the_payment(): void
    {
        $customer = $this->makeCustomer();
        $foreign = $this->makePaymentMethod($this->makeCustomer(['email' => 'o@example.com']), ['provider' => 'fake', 'provider_reference' => 'tok_taken']);
        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription($customer)->id)->firstOrFail();
        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'fake'], $this->apiHeaders())->assertOk()->json();

        $this->sendCallback(['callback_id' => 'cb1', 'payment_id' => $payment['id'], 'status' => 'succeeded', 'payment_method_details' => ['token' => 'tok_taken']], 'fake', 'fake_secret')->assertOk();

        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertSame(0, $customer->paymentMethods()->count());
        $this->assertSame($foreign->customer_id, $foreign->refresh()->customer_id);
    }

    public function test_a_token_over_the_cap_leaves_no_orphan_payment_method(): void
    {
        $customer = $this->makeCustomer();
        foreach (range(1, PaymentMethodService::MAX_PER_CUSTOMER) as $i) {
            $this->makePaymentMethod($customer);
        }
        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription($customer)->id)->firstOrFail();
        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'fake'], $this->apiHeaders())->assertOk()->json();

        $this->sendCallback(['callback_id' => 'cb1', 'payment_id' => $payment['id'], 'status' => 'succeeded', 'payment_method_details' => ['token' => 'tok_new']], 'fake', 'fake_secret')->assertOk();

        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertSame(0, PaymentMethod::query()->where('provider_reference', 'tok_new')->count());
        $this->assertNull(Payment::query()->findOrFail($payment['id'])->payment_method_id);
    }
}
