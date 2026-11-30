<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\GatewayCustomers;
use App\Billing\Payments\Gateways\Drivers\StripeDriver;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Event;
use App\Models\GatewayCustomer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\ProviderCallback;
use App\Models\Refund;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StripeDriverTest extends TestCase
{
    private const API = 'https://api.stripe.com';

    private const KEY = 'sk_test_51SecretKeyValue9876';

    private const WHSEC = 'whsec_test_signing_secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers.stripe' => StripeDriver::class]);
        // The session endpoint answers whatever the test sets last; later Http::fake() calls only add other URLs.
        Http::fake([
            self::API.'/v1/checkout/sessions' => fn () => Http::response(...$this->sessionAnswer),
            self::API.'/v1/customers' => Http::response(['id' => 'cus_stripe_1', 'object' => 'customer', 'livemode' => false]),
        ]);
        $this->sessionAnswer = [[]];
    }

    protected array $sessionAnswer = [];

    protected function answerSessions(array $body, int $status = 200): void
    {
        $this->sessionAnswer = [$body, $status];
    }

    protected function gateway(bool $live = false, array $credentials = []): PaymentGateway
    {
        $create = fn () => PaymentGateway::create([
            'driver' => 'stripe', 'name' => 'Stripe', 'active' => true,
            'credentials' => $credentials + ['secret_key' => $live ? 'sk_live_51SecretKeyValue1234' : self::KEY, 'webhook_secret' => self::WHSEC],
        ]);

        return $live ? $this->inMode(true, $create) : $create();
    }

    protected function openInvoice(bool $auto = false, array $price = []): Invoice
    {
        $subscription = $this->makeSubscription(items: $this->makePrice($price), options: $auto ? ['collection_method' => 'charge_automatically'] : []);

        return Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();
    }

    /** Starts a payment through the API and returns [pay_ row, return token]. */
    protected function start(Invoice $invoice, string $session = 'cs_test_1'): Payment
    {
        $this->answerSessions(['id' => $session, 'url' => "https://checkout.stripe.com/c/pay/{$session}", 'livemode' => false]);
        $id = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'return_url' => 'https://shop.test/done'], $this->apiHeaders())
            ->assertOk()->json();
        $this->assertSame('requires_action', $id['status'], json_encode($id));
        $id = $id['id'];

        return Payment::query()->findOrFail($id);
    }

    protected function intent(Payment $payment, array $overrides = []): array
    {
        return $overrides + [
            'id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $payment->amount, 'amount_received' => $payment->amount,
            'currency' => $payment->currency, 'livemode' => false, 'customer' => 'cus_1', 'setup_future_usage' => 'off_session',
            'metadata' => ['payment_id' => $payment->id, 'flow' => 'checkout'],
            'payment_method' => [
                'id' => 'pm_1', 'type' => 'card', 'billing_details' => ['name' => 'Jenny Rosen', 'email' => 'jenny@example.com', 'phone' => null, 'address' => ['country' => 'US', 'city' => null]],
                'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030],
            ],
        ];
    }

    protected function checkout(Payment $payment, array $overrides = [], ?array $intent = null): array
    {
        return $overrides + [
            'id' => 'cs_test_1', 'status' => 'complete', 'payment_status' => 'paid', 'livemode' => false,
            'metadata' => ['payment_id' => $payment->id], 'payment_intent' => $intent ?? $this->intent($payment),
        ];
    }

    protected function webhook(PaymentGateway $gateway, array $event, ?string $signature = null, string $secret = self::WHSEC, ?int $timestamp = null)
    {
        $raw = json_encode($event + ['livemode' => $gateway->livemode]);
        $t = $timestamp ?? now()->timestamp;
        $header = $signature ?? "t={$t},v1=".hash_hmac('sha256', "{$t}.{$raw}", 'whsec_other').',v1='.hash_hmac('sha256', "{$t}.{$raw}", $secret).',v0=junk';

        return $this->call('POST', "/webhooks/gateways/{$gateway->id}", [], [], [], $this->transformHeadersToServerVars([
            'Stripe-Signature' => $header, 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    protected function event(string $id, string $type, array $object): array
    {
        return ['id' => $id, 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
    }

    public function test_a_checkout_session_is_created_with_the_exact_request_and_the_return_is_verified_with_stripe(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice(auto: true);
        $payment = $this->start($invoice);
        $token = $payment->return_token;

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $payment->redirect_url);
        $this->assertSame($gateway->id, $payment->payment_gateway_id);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/checkout/sessions' && $r->method() === 'POST'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY) && $r->hasHeader('Idempotency-Key', $payment->id) && $r->hasHeader('Stripe-Version')
            && $r['mode'] === 'payment' && $r['success_url'] === url("/pay/return/{$token}") && $r['cancel_url'] === 'https://shop.test/done'
            && $r['client_reference_id'] === $payment->id && $r['metadata']['payment_id'] === $payment->id
            && $r['line_items'][0]['price_data']['currency'] === 'usd' && $r['line_items'][0]['price_data']['unit_amount'] === 1000
            && $r['payment_intent_data']['setup_future_usage'] === 'off_session' && $r['payment_intent_data']['metadata']['payment_id'] === $payment->id
            && $r['customer'] === 'cus_stripe_1' && ! isset($r['customer_creation']) && ! isset($r['customer_email']));
        // Checkout runs under a Stripe customer of ours that names our customer, so cards added to it later map back.
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/customers' && $r['metadata']['billing_customer'] === $invoice->customer_id
            && $r['metadata']['payment_gateway'] === $gateway->id && $r->hasHeader('Idempotency-Key', "customer_{$payment->id}"));
        $this->assertDatabaseHas('gateway_customers', ['payment_gateway_id' => $gateway->id, 'customer_id' => $invoice->customer_id, 'reference' => 'cus_stripe_1']);

        // An open or unpaid session is not a payment, whatever the browser claims.
        Http::fake([self::API.'/v1/checkout/sessions/cs_test_1*' => Http::sequence()
            ->push($this->checkout($payment, ['status' => 'open', 'payment_status' => 'unpaid'], $this->intent($payment, ['status' => 'requires_payment_method'])))
            ->push($this->checkout($payment))]);
        $this->get("/pay/return/{$token}?payment_status=paid")->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=requires_action");
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);

        $this->get("/pay/return/{$token}")->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=succeeded");
        $this->get("/pay/return/{$token}")->assertRedirect();

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::API.'/v1/checkout/sessions/cs_test_1?')
            && str_contains(urldecode($r->url()), 'expand[0]=payment_intent.payment_method'));
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        $this->assertDatabaseHas('payment_methods', ['provider' => 'stripe', 'payment_gateway_id' => $gateway->id, 'provider_reference' => 'pm_1', 'customer_id' => $invoice->customer_id]);
    }

    public function test_a_mapped_stripe_customer_is_reused_and_one_deleted_at_stripe_is_replaced_once(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        GatewayCustomer::create(['payment_gateway_id' => $gateway->id, 'customer_id' => $invoice->customer_id, 'reference' => 'cus_gone']);
        Http::swap(new Factory);
        // As in Stripe's sandbox: a deleted customer still reads back ({deleted: true}) and a session for it is not refused.
        Http::fake([self::API.'/v1/*' => fn (HttpRequest $r) => match (true) {
            $r->method() === 'GET' && str_ends_with($r->url(), '/v1/customers/cus_gone') => Http::response(['id' => 'cus_gone', 'object' => 'customer', 'deleted' => true]),
            $r->method() === 'POST' && str_ends_with($r->url(), '/v1/customers') => Http::response(['id' => 'cus_stripe_new', 'livemode' => false]),
            default => Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1', 'livemode' => false]),
        }]);

        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'requires_action');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/checkout/sessions') && $r['customer'] === 'cus_stripe_new');
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/checkout/sessions') && $r['customer'] === 'cus_gone');
        $this->assertSame('cus_stripe_new', $this->inMode(false, fn () => app(GatewayCustomers::class)->reference($gateway->id, $invoice->customer_id)));
    }

    public function test_send_invoice_payments_do_not_save_a_card_and_zero_decimal_amounts_are_sent_as_they_are(): void
    {
        $this->gateway();
        $payment = $this->start($this->openInvoice(price: ['currency' => 'jpy', 'unit_amount' => 1500]));

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/checkout/sessions' && $r['line_items'][0]['price_data']['currency'] === 'jpy' && $r['line_items'][0]['price_data']['unit_amount'] === 1500
            && ! isset($r['payment_intent_data']['setup_future_usage']));
        $this->assertSame(1500, $payment->amount);
    }

    public function test_an_expired_session_cancels_the_payment_without_counting_an_attempt_and_a_refused_start_fails_it(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        $payment = $this->start($invoice);
        Http::fake([self::API.'/v1/checkout/sessions/cs_test_1*' => Http::response($this->checkout($payment, ['status' => 'expired', 'payment_status' => 'unpaid'], $this->intent($payment, ['status' => 'requires_payment_method'])))]);

        $this->get("/pay/return/{$payment->return_token}")->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=canceled");
        $this->assertSame(PaymentStatus::Canceled, $payment->fresh()->status);
        $this->assertFalse((bool) $invoice->fresh()->attempted);

        $this->answerSessions(['error' => ['type' => 'invalid_request_error', 'code' => 'parameter_invalid_integer', 'message' => 'Invalid integer.']], 400);
        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'failed')->assertJsonPath('failure_code', 'parameter_invalid_integer');
    }

    public function test_webhooks_need_a_valid_fresh_signature_with_any_matching_v1_value(): void
    {
        $gateway = $this->gateway();
        $event = $this->event('evt_x', 'customer.created', ['id' => 'cus_1']);
        $raw = json_encode($event + ['livemode' => false]);

        $this->webhook($gateway, $event)->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, $event, secret: 'whsec_forged')->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        $this->webhook($gateway, $event, timestamp: now()->timestamp - 301)->assertStatus(401);
        $this->webhook($gateway, $event, timestamp: now()->timestamp - 299)->assertOk();
        $this->webhook($gateway, $event, signature: 'v1='.hash_hmac('sha256', $raw, self::WHSEC))->assertStatus(401);
        $this->webhook($gateway, $event, signature: '')->assertStatus(401);

        $bare = $this->gateway(credentials: ['webhook_secret' => '']);
        $this->webhook($bare, $event)->assertStatus(401);
    }

    public function test_webhook_events_settle_once_and_replays_other_modes_and_unknown_payments_are_ignored(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice(auto: true);
        $payment = $this->start($invoice);
        $intent = $this->intent($payment);
        Http::fake([self::API.'/v1/payment_intents/pi_1*' => Http::response($intent)]);

        // The browser-side events of a session that is not paid yet change nothing.
        $this->webhook($gateway, $this->event('evt_0', 'checkout.session.completed', $this->checkout($payment, ['payment_status' => 'unpaid', 'payment_intent' => 'pi_1'])))->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, $this->event('evt_0b', 'payment_intent.payment_failed', ['id' => 'pi_1', 'metadata' => $intent['metadata']]))->assertOk();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $paid = $this->event('evt_1', 'checkout.session.completed', $this->checkout($payment, ['payment_intent' => 'pi_1']));
        $this->webhook($gateway, $paid)->assertOk();
        $this->webhook($gateway, $paid)->assertOk();
        $this->webhook($gateway, $this->event('evt_2', 'payment_intent.succeeded', $intent))->assertOk();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        $this->assertDatabaseHas('payment_methods', ['provider_reference' => 'pm_1', 'payment_gateway_id' => $gateway->id]);
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/v1/payment_intents/pi_1?'));

        // A live-mode event on a test connection and an event of another payment are acknowledged and ignored.
        $other = $this->event('evt_3', 'payment_intent.succeeded', ['id' => 'pi_9', 'metadata' => ['payment_id' => 'pay_unknown']]);
        $this->webhook($gateway, $other)->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, $this->event('evt_4', 'payment_intent.succeeded', $intent) + ['livemode' => true])->assertOk()->assertJsonPath('ignored', true);
    }

    public function test_async_failure_and_session_expiry_arrive_by_webhook(): void
    {
        $gateway = $this->gateway();
        $failed = $this->start($this->openInvoice());
        $this->webhook($gateway, $this->event('evt_f', 'checkout.session.async_payment_failed', $this->checkout($failed, ['payment_status' => 'unpaid'])))->assertOk();
        $this->assertSame(PaymentStatus::Failed, $failed->fresh()->status);
        $this->assertSame('payment_failed', $failed->fresh()->failure_code);

        $expired = $this->start($this->openInvoice(), 'cs_test_2');
        $this->webhook($gateway, $this->event('evt_e', 'checkout.session.expired', $this->checkout($expired, ['id' => 'cs_test_2', 'status' => 'expired', 'payment_status' => 'unpaid'])))->assertOk();
        $this->assertSame(PaymentStatus::Canceled, $expired->fresh()->status);
    }

    public function test_an_amount_mismatch_is_blocked_and_the_money_is_refunded_at_stripe(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $payment = $this->start($invoice);
        $short = $this->intent($payment, ['amount' => 999, 'amount_received' => 999]);
        Http::fake([
            self::API.'/v1/checkout/sessions/cs_test_1*' => Http::response($this->checkout($payment, intent: $short)),
            self::API.'/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'succeeded']),
        ]);

        $this->get("/pay/return/{$payment->return_token}")->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=failed");

        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame('amount_mismatch', $payment->fresh()->failure_code);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/refunds' && $r['payment_intent'] === 'pi_1' && $r->hasHeader('Idempotency-Key', 'mismatch_pi_1'));

        // The same through a webhook of another payment; a wrong currency counts too.
        $second = $this->start($this->openInvoice(), 'cs_test_2');
        Http::fake([
            self::API.'/v1/payment_intents/pi_2*' => Http::response($this->intent($second, ['id' => 'pi_2', 'currency' => 'eur'])),
            self::API.'/v1/refunds' => Http::response(['id' => 're_2', 'status' => 'succeeded']),
        ]);
        $this->webhook($gateway, $this->event('evt_m', 'payment_intent.succeeded', ['id' => 'pi_2', 'metadata' => ['payment_id' => $second->id]]))->assertOk();

        $this->assertSame('amount_mismatch', $second->fresh()->failure_code);
        $this->assertSame(0, Event::query()->where('type', 'payment.succeeded')->count());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/refunds' && $r['payment_intent'] === 'pi_2');
    }

    public function test_renewals_charge_the_saved_card_off_session_and_declines_enter_dunning(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        $gateway = $this->gateway();
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer, ['type' => 'card', 'provider' => 'stripe', 'payment_gateway_id' => $gateway->id, 'provider_reference' => 'pm_saved',
            'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]]);
        $customer->update(['invoice_settings' => ['default_payment_method' => $method->id]]);
        $subscription = $this->makeSubscription($customer, options: ['collection_method' => 'charge_automatically']);
        Invoice::query()->where('subscription_id', $subscription->id)->get()->each(fn (Invoice $i) => $i->isOpen() && app(InvoiceService::class)->markPaid($i, outOfBand: true));

        Http::fake([
            self::API.'/v1/payment_methods/pm_saved' => Http::response(['id' => 'pm_saved', 'customer' => 'cus_9']),
            self::API.'/v1/payment_intents' => Http::sequence()
                ->push(['id' => 'pi_r1', 'status' => 'succeeded', 'amount' => 1000, 'amount_received' => 1000, 'currency' => 'usd', 'livemode' => false])
                ->push(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.', 'payment_intent' => ['id' => 'pi_r2', 'status' => 'requires_payment_method']]], 402)
                ->push(['error' => ['type' => 'card_error', 'code' => 'authentication_required', 'message' => 'Authentication required.', 'payment_intent' => ['id' => 'pi_r3', 'status' => 'requires_action']]], 402),
        ]);

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/payment_intents' && $r['amount'] === 1000 && $r['currency'] === 'usd' && $r['customer'] === 'cus_9'
            && $r['payment_method'] === 'pm_saved' && $r['off_session'] === 'true' && $r['confirm'] === 'true' && $r['metadata']['flow'] === 'off_session'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->latest('created_at')->latest('id')->firstOrFail();
        $this->assertSame(InvoiceStatus::Paid, $renewal->status);
        $this->assertSame('pi_r1', Payment::query()->where('invoice_id', $renewal->id)->value('provider_reference'));

        $this->travelTo($subscription->refresh()->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $declined = Invoice::query()->where('subscription_id', $subscription->id)->latest('created_at')->latest('id')->firstOrFail();
        $this->assertSame(InvoiceStatus::Open, $declined->status);
        $this->assertSame('card_declined', $declined->last_payment_error['code']);
        $this->assertSame(PaymentStatus::Failed, Payment::query()->where('invoice_id', $declined->id)->value('status'));
    }

    public function test_reconciliation_retrieves_the_session_and_the_intent_of_a_processing_renewal_charge(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $payment = $this->start($invoice);
        $renewal = $this->openInvoice(auto: true);
        $charge = Payment::create([
            'invoice_id' => $renewal->id, 'customer_id' => $renewal->customer_id, 'provider' => 'stripe', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => 'pi_proc', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Pending,
        ]);
        Http::fake([
            self::API.'/v1/checkout/sessions/cs_test_1*' => Http::sequence()
                ->push($this->checkout($payment, ['status' => 'open', 'payment_status' => 'unpaid'], $this->intent($payment, ['status' => 'requires_payment_method'])))
                ->push($this->checkout($payment)),
            self::API.'/v1/payment_intents/pi_proc*' => Http::sequence()
                ->push($this->intent($charge, ['id' => 'pi_proc', 'status' => 'processing', 'metadata' => ['payment_id' => $charge->id, 'flow' => 'off_session']]))
                ->push($this->intent($charge, ['id' => 'pi_proc', 'setup_future_usage' => null, 'metadata' => ['payment_id' => $charge->id, 'flow' => 'off_session']])),
        ]);

        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, $charge->fresh()->status);

        $this->travel(10)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::API.'/v1/payment_intents/pi_proc?') && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $renewal->fresh()->status);
        $this->assertSame(PaymentStatus::Succeeded, $charge->fresh()->status);
    }

    public function test_refunds_go_through_stripe_for_session_and_payment_intent_references(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $make = fn (string $reference) => Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'stripe', 'payment_gateway_id' => PaymentGateway::query()->value('id'),
            'provider_reference' => $reference, 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        $payment = $make('cs_paid');
        Http::fake([
            self::API.'/v1/checkout/sessions/cs_paid' => Http::response(['id' => 'cs_paid', 'payment_intent' => 'pi_paid']),
            self::API.'/v1/refunds' => Http::sequence()
                ->push(['id' => 're_1', 'status' => 'succeeded'])
                ->push(['id' => 're_2', 'status' => 'pending'])
                ->push(['error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded', 'message' => 'Charge already refunded.']], 400)
                ->push(['id' => 're_3', 'status' => 'succeeded'])
                ->push(['id' => 're_4', 'status' => 'failed', 'failure_reason' => 'expired_or_canceled_card'])
                ->push(['id' => 're_5', 'status' => 'succeeded']),
        ]);
        $url = "/v1/payments/{$payment->id}/refunds";

        $this->postJson($url, ['amount' => 400, 'reason' => 'requested_by_customer'], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 're_1')->assertJsonPath('status', 'succeeded');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/refunds' && $r['payment_intent'] === 'pi_paid' && $r['amount'] === 400
            && $r['reason'] === 'requested_by_customer' && $r->hasHeader('Idempotency-Key', "refund_{$payment->id}_1000_400"));

        $this->postJson($url, ['amount' => 100], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($url, [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed');
        // A pending refund still counts: the next refund gets its own key instead of replaying an earlier one.
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/refunds' && $r->hasHeader('Idempotency-Key', "refund_{$payment->id}_500_500"));
        $this->assertSame(400, $payment->fresh()->refunded_amount);

        // Stripe reports the outcome of a refund it issued: not changed by hand. A failed refund gives its amount back;
        // the retry of that amount must not replay the failed one's key.
        $this->postJson("{$url}/".Refund::query()->where('reference', 're_2')->value('id'), ['status' => 'failed'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'refund_managed_by_gateway');
        $this->webhook($gateway, $this->event('evt_re_2', 'refund.updated', [
            'id' => 're_2', 'object' => 'refund', 'amount' => 100, 'currency' => 'usd', 'status' => 'failed', 'payment_intent' => 'pi_paid',
            'livemode' => false, 'metadata' => ['payment_id' => $payment->id],
        ]))->assertOk();
        $this->assertSame(['failed', 'gateway'], [Refund::query()->where('reference', 're_2')->value('status')->value, Refund::query()->where('reference', 're_2')->value('issued_via')]);
        $this->postJson($url, ['amount' => 100], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 're_3');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/refunds' && $r->hasHeader('Idempotency-Key', "refund_{$payment->id}_600_100_1"));

        // A refund Stripe created as failed is kept, so the retry does not get the failed one back.
        $this->postJson($url, ['amount' => 200], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed');
        $this->assertDatabaseHas('refunds', ['reference' => 're_4', 'status' => 'failed', 'amount' => 200]);
        $this->postJson($url, ['amount' => 200], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 're_5');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/refunds' && $r->hasHeader('Idempotency-Key', "refund_{$payment->id}_500_200_2"));
        $this->assertSame(700, $payment->fresh()->refunded_amount);
    }

    public function test_test_and_live_connections_are_isolated(): void
    {
        $live = $this->gateway(live: true);
        $test = $this->gateway();
        $invoice = $this->openInvoice();

        // A live key on a test connection (and the reverse) never reaches Stripe.
        $wrong = $this->gateway(credentials: ['secret_key' => 'sk_live_51WrongMode0000']);
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => $wrong->id], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'failed')->assertJsonPath('failure_code', 'invalid_credentials');
        $swapped = $this->gateway(live: true, credentials: ['secret_key' => self::KEY]);
        $liveInvoice = $this->inMode(true, fn () => $this->openInvoice());
        $this->postJson('/v1/payments', ['invoice' => $liveInvoice->id, 'payment_gateway' => $swapped->id], $this->apiHeaders(true))->assertOk()->assertJsonPath('failure_code', 'invalid_credentials');
        Http::assertNothingSent();

        // A Stripe object of the other mode is refused as well.
        $this->answerSessions(['id' => 'cs_live_1', 'url' => 'https://checkout.stripe.com/x', 'livemode' => true]);
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => $test->id], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'failed');

        // A webhook signed for the live connection does not verify against the test connection's secret and vice versa.
        $liveEvent = $this->event('evt_l', 'customer.created', []);
        $this->webhook($test, $liveEvent, secret: 'whsec_live_only')->assertStatus(401);
        $this->webhook($live, $liveEvent, secret: 'whsec_live_only')->assertStatus(401);
        $this->webhook($live, $liveEvent)->assertOk();
    }

    public function test_credentials_never_appear_in_api_output_events_logs_or_failure_messages(): void
    {
        $logged = [];
        EventBus::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.json_encode($e->context);
        });
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $secrets = [self::KEY, self::WHSEC];

        // Stripe echoing the key in an error, and a server error during verification.
        $this->answerSessions(['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: '.self::KEY]], 400);
        $failed = $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'failed');
        $payment = Payment::query()->findOrFail($failed->json('id'));

        $open = $this->openInvoice();
        $started = $this->start($open, 'cs_test_5');
        Http::fake([self::API.'/v1/checkout/sessions/cs_test_5*' => Http::response('boom '.self::KEY, 500)]);
        $this->get("/pay/return/{$started->return_token}")->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $started->fresh()->status);

        $dump = json_encode([
            $failed->json(), $payment->getAttributes(), Event::query()->get()->toArray(), $logged,
            $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->assertOk()->assertJsonPath('credentials.secret_key', '••••9876')->json(),
            $this->getJson("/v1/payments/{$started->id}", $this->apiHeaders())->json(),
        ]);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_refunds_made_in_the_stripe_dashboard_are_mirrored_once_and_status_changes_update_them(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'stripe', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => 'cs_paid', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        app(InvoiceService::class)->markPaid($invoice, $payment);
        $refund = fn (string $id, int $amount, string $status, array $extra = []) => $extra + [
            'id' => $id, 'object' => 'refund', 'amount' => $amount, 'currency' => 'usd', 'status' => $status, 'payment_intent' => 'pi_paid',
            'charge' => 'ch_1', 'reason' => null, 'livemode' => false, 'metadata' => [],
        ];
        $dashboard = $refund('re_d1', 300, 'succeeded', ['reason' => 'requested_by_customer']);
        $pending = $refund('re_d2', 200, 'pending');
        Http::fake([
            self::API.'/v1/payment_intents/pi_paid*' => Http::response(['id' => 'pi_paid', 'metadata' => ['payment_id' => $payment->id]]),
            self::API.'/v1/payment_intents/pi_foreign*' => Http::response(['id' => 'pi_foreign', 'metadata' => []]),
            self::API.'/v1/checkout/sessions/cs_paid' => Http::response(['id' => 'cs_paid', 'payment_intent' => 'pi_paid']),
            self::API.'/v1/refunds?*' => fn () => Http::response(['object' => 'list', 'data' => [$pending, $dashboard, $refund('re_own', 100, 'succeeded', ['metadata' => ['payment_id' => $payment->id]])]]),
            self::API.'/v1/refunds' => Http::response(['id' => 're_own', 'status' => 'succeeded']),
        ]);

        $this->webhook($gateway, $this->event('evt_r1', 'refund.created', $dashboard))->assertOk();
        $this->webhook($gateway, $this->event('evt_r1', 'refund.created', $dashboard))->assertOk();
        $this->webhook($gateway, $this->event('evt_r2', 'refund.updated', $dashboard))->assertOk();

        $recorded = Refund::query()->where('reference', 're_d1')->sole();
        $this->assertSame([300, 'succeeded', 'requested_by_customer', $payment->id], [$recorded->amount, $recorded->status->value, $recorded->reason, $recorded->payment_id]);
        $this->assertSame(300, $payment->fresh()->refunded_amount);
        $this->assertSame(1, Event::query()->where('type', 'payment.refunded')->count());
        // Stripe is the source of truth for its refunds: they are never reversed by hand.
        $this->postJson("/v1/payments/{$payment->id}/refunds/{$recorded->id}", ['status' => 'failed'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'refund_managed_by_gateway');
        $this->assertSame('succeeded', $recorded->fresh()->status->value);
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/v1/payment_intents/pi_paid') && $r->method() === 'GET');

        // A refund we issued ourselves is matched by its reference and not recorded twice by the charge event.
        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 100], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 're_own');
        $this->webhook($gateway, $this->event('evt_c1', 'charge.refunded', ['id' => 'ch_1', 'payment_intent' => 'pi_paid', 'metadata' => ['payment_id' => $payment->id]]))->assertOk();

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::API.'/v1/refunds?') && $r['charge'] === 'ch_1');
        $this->assertSame(3, Refund::query()->count());
        $this->assertSame('pending', Refund::query()->where('reference', 're_d2')->value('status')->value);
        $this->assertSame(400, $payment->fresh()->refunded_amount);

        $this->webhook($gateway, $this->event('evt_r3', 'charge.refund.updated', $refund('re_d2', 200, 'succeeded')))->assertOk();
        $this->assertSame(600, $payment->fresh()->refunded_amount);
        // A succeeded refund Stripe later fails is reversed once: refunded_amount and the refundable amount get it back.
        $this->webhook($gateway, $this->event('evt_r4', 'refund.updated', $refund('re_d2', 200, 'failed')))->assertOk();
        $this->webhook($gateway, $this->event('evt_r4b', 'refund.failed', $refund('re_d2', 200, 'failed')))->assertOk();
        $this->webhook($gateway, $this->event('evt_r4c', 'charge.refund.updated', $refund('re_d2', 200, 'canceled')))->assertOk();
        $this->assertSame(400, $payment->fresh()->refunded_amount);
        $this->assertSame('failed', Refund::query()->where('reference', 're_d2')->value('status')->value);
        $this->assertSame(['status' => 'succeeded'], Event::query()->where('type', 'refund.updated')->orderByDesc('id')->first()->previous_attributes);
        $this->assertSame(1, Event::query()->where('type', 'refund.failed')->count());
        $this->assertNull($payment->fresh()->requires_refund_at);

        // Another payment's refund, one beyond what is left and one of another mode change nothing.
        $this->webhook($gateway, $this->event('evt_r5', 'refund.created', $refund('re_x', 100, 'succeeded', ['payment_intent' => 'pi_foreign'])))->assertOk()->assertJsonPath('ignored', true);
        Log::spy();
        $this->webhook($gateway, $this->event('evt_r6', 'refund.created', $refund('re_big', 900, 'succeeded')))->assertOk();
        $this->webhook($gateway, $this->event('evt_r7', 'refund.created', $refund('re_live', 100, 'succeeded')) + ['livemode' => true])->assertOk()->assertJsonPath('ignored', true);
        $this->assertSame(3, Refund::query()->count());
        $this->assertSame(400, $payment->fresh()->refunded_amount);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ($context['reference'] ?? null) === 're_big' && $context['code'] === 'amount_too_large')->once();

        // The refund of a mismatch the driver refunded changes nothing; one of a payment not settled yet is resent later.
        $payments = fn (string $reference, PaymentStatus $status) => Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'stripe', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => $reference, 'amount' => 1000, 'currency' => 'usd', 'status' => $status,
        ]);
        $mismatch = $payments('cs_mismatch', PaymentStatus::Failed);
        $open = $payments('cs_open', PaymentStatus::RequiresAction);
        $this->webhook($gateway, $this->event('evt_r8', 'refund.created', $refund('re_mm', 1000, 'succeeded', ['metadata' => ['payment_id' => $mismatch->id]])))->assertOk();
        $this->webhook($gateway, $this->event('evt_r9', 'refund.created', $refund('re_early', 100, 'succeeded', ['metadata' => ['payment_id' => $open->id]])))->assertStatus(409);
        $this->assertSame(3, Refund::query()->count());
        $this->assertFalse(ProviderCallback::query()->where('callback_id', 'evt_r9')->exists());
    }

    public function test_money_collected_for_a_voided_invoice_stays_flagged_until_refunded_and_again_when_the_refund_fails(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $payment = $this->start($invoice);
        app(InvoiceService::class)->void($invoice);
        $refund = fn (string $status) => ['id' => 're_v', 'object' => 'refund', 'amount' => $payment->amount, 'currency' => 'usd', 'status' => $status,
            'payment_intent' => 'pi_1', 'livemode' => false, 'metadata' => ['payment_id' => $payment->id]];

        Http::fake([self::API.'/v1/payment_intents/pi_1*' => Http::response($this->intent($payment))]);
        $this->webhook($gateway, $this->event('evt_v1', 'checkout.session.completed', $this->checkout($payment, ['payment_intent' => 'pi_1'])))->assertOk();

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->requires_refund_at);
        $this->assertSame(InvoiceStatus::Void, $invoice->fresh()->status);

        $this->webhook($gateway, $this->event('evt_v2', 'refund.created', $refund('succeeded')))->assertOk();
        $this->assertNull($payment->fresh()->requires_refund_at);

        $this->webhook($gateway, $this->event('evt_v3', 'refund.updated', $refund('failed')))->assertOk();
        $this->assertSame(0, $payment->fresh()->refunded_amount);
        $this->assertNotNull($payment->fresh()->requires_refund_at);
        $this->assertSame(2, Event::query()->where('type', 'payment.requires_refund')->where('object_id', $payment->id)->count());
    }

    public function test_only_refunds_stripe_issued_or_reported_follow_its_webhooks_and_the_merchants_own_stay_changeable(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'stripe', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => 'cs_paid', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        app(InvoiceService::class)->markPaid($invoice, $payment);
        Http::fake([
            self::API.'/v1/checkout/sessions/cs_paid' => Http::response(['id' => 'cs_paid', 'payment_intent' => 'pi_paid']),
            self::API.'/v1/refunds' => Http::response(['id' => 're_issued', 'status' => 'pending']),
        ]);
        $url = "/v1/payments/{$payment->id}/refunds";
        $notice = fn (string $id, string $status) => ['id' => $id, 'object' => 'refund', 'amount' => 100, 'currency' => 'usd', 'status' => $status,
            'payment_intent' => 'pi_paid', 'livemode' => false, 'metadata' => ['payment_id' => $payment->id]];

        $issued = $this->postJson($url, ['amount' => 100], $this->apiHeaders())->assertOk()->assertJsonPath('issued_via', 'gateway')->json('id');
        $this->webhook($gateway, $this->event('evt_m1', 'refund.created', $notice('re_dash', 'succeeded')))->assertOk();
        $byHand = $this->postJson($url, ['reference' => 're_typed', 'amount' => 100, 'status' => 'pending'], $this->apiHeaders())->assertOk()->assertJsonPath('issued_via', 'recorded')->json('id');
        $own = $this->postJson($url, ['reference' => 'bank_back_1', 'amount' => 100, 'status' => 'pending'], $this->apiHeaders())->assertOk()->json('id');
        $mirrored = Refund::query()->where('reference', 're_dash')->sole();
        $this->getJson("{$url}/{$mirrored->id}", $this->apiHeaders())->assertJsonPath('issued_via', 'mirrored');

        foreach ([[$issued, 'succeeded'], [$mirrored->id, 'failed']] as [$id, $status]) {
            $this->postJson("{$url}/{$id}", ['status' => $status], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'refund_managed_by_gateway');
        }

        // The merchant's own refund changes by hand, both ways; the one typed under Stripe's id becomes Stripe's once reported.
        $this->postJson("{$url}/{$own}", ['status' => 'succeeded'], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'succeeded');
        $this->postJson("{$url}/{$own}", ['status' => 'failed'], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'failed');
        $this->webhook($gateway, $this->event('evt_m2', 'refund.updated', $notice('re_typed', 'succeeded')))->assertOk();
        $this->getJson("{$url}/{$byHand}", $this->apiHeaders())->assertJsonPath('status', 'succeeded')->assertJsonPath('issued_via', 'mirrored');
        $this->postJson("{$url}/{$byHand}", ['status' => 'failed'], $this->apiHeaders())->assertStatus(400);
        $this->assertSame(200, $payment->fresh()->refunded_amount);
    }

    public function test_the_backfill_marks_refunds_with_the_gateways_id_shape_as_the_gateways(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $make = fn (string $provider, ?string $connection, array $references) => collect($references)->map(function (string $reference) use ($invoice, $provider, $connection) {
            $payment = Payment::create([
                'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => $provider, 'payment_gateway_id' => $connection,
                'provider_reference' => "{$provider}_{$reference}", 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
            ]);

            return app(RefundRecorder::class)->record($payment, ['reference' => $reference, 'amount' => 100])->id;
        });
        $stripe = $make('stripe', $gateway->id, ['re_3Pq9', 'pyr_1Ab', 'bank-77']);
        $paypal = $make('paypal', $gateway->id, ['8MC585209K746392H', 'my-ref']);
        $platform = $make('fake', null, ['re_3Zz']);
        $migration = require database_path('migrations/2026_12_06_000100_integrity_add_issued_via_to_refunds.php');

        $migration->down();
        $migration->up();

        $via = Refund::query()->pluck('issued_via', 'id');
        $this->assertSame(['gateway', 'gateway', 'recorded', 'gateway', 'recorded', 'recorded'], $stripe->merge($paypal)->merge($platform)->map(fn ($id) => $via[$id])->all());
    }

    /** Fresh stubs for /v1/webhook_endpoints only: the list answers $listed, each create the next of $created, deletes succeed. */
    /** GET /v1/... answers the object at that path (404 otherwise); POSTs answer as in setUp(). */
    protected function stripeObjects(array $objects): void
    {
        Http::swap(new Factory);
        Http::fake([self::API.'/v1/*' => function (HttpRequest $r) use ($objects) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);

            return match (true) {
                $r->method() === 'POST' && $path === '/v1/checkout/sessions' => Http::response(...$this->sessionAnswer),
                $r->method() === 'POST' && $path === '/v1/customers' => Http::response(['id' => 'cus_stripe_1', 'livemode' => false]),
                $r->method() === 'GET' && isset($objects[$path]) => Http::response($objects[$path] + ['livemode' => false]),
                default => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']], 404),
            };
        }]);
    }

    protected function card(string $id, ?string $customer, array $card = []): array
    {
        return ['id' => $id, 'object' => 'payment_method', 'type' => 'card', 'customer' => $customer, 'livemode' => false,
            'billing_details' => ['name' => 'Jenny Rosen', 'email' => null, 'phone' => null, 'address' => ['country' => 'US', 'city' => null]],
            'card' => $card + ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]];
    }

    public function test_cards_added_at_stripe_are_mirrored_on_the_mapped_customer_updated_and_detached_once(): void
    {
        $gateway = $this->gateway();
        $mapped = $this->makeCustomer();
        GatewayCustomer::create(['payment_gateway_id' => $gateway->id, 'customer_id' => $mapped->id, 'reference' => 'cus_stripe_A']);
        $tagged = $this->makeCustomer(['email' => 'b@example.com']);
        $foreign = $this->inMode(false, fn () => $this->makeCustomer(['email' => 'x@example.com']), $this->createAccount());
        $this->stripeObjects([
            '/v1/payment_methods/pm_a' => $this->card('pm_a', 'cus_stripe_A'),
            '/v1/payment_methods/pm_b' => $this->card('pm_b', 'cus_stripe_B'),
            '/v1/customers/cus_stripe_B' => ['id' => 'cus_stripe_B', 'metadata' => ['billing_customer' => $tagged->id]],
            '/v1/payment_methods/pm_x' => $this->card('pm_x', 'cus_stripe_X'),
            '/v1/customers/cus_stripe_X' => ['id' => 'cus_stripe_X', 'metadata' => ['billing_customer' => $foreign->id]],
            '/v1/payment_methods/pm_live' => ['livemode' => true] + $this->card('pm_live', 'cus_stripe_A'),
        ]);

        $attached = $this->event('evt_pm_a', 'payment_method.attached', ['id' => 'pm_a']);
        $this->webhook($gateway, $attached)->assertOk()->assertJsonMissingPath('ignored');
        $this->webhook($gateway, $attached)->assertOk();
        $this->webhook($gateway, $this->event('evt_pm_b', 'payment_method.attached', ['id' => 'pm_b']))->assertOk();
        // A Stripe customer naming a customer of another account, and an object of the other mode, are ignored.
        $this->webhook($gateway, $this->event('evt_pm_x', 'payment_method.attached', ['id' => 'pm_x']))->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, $this->event('evt_pm_l', 'payment_method.attached', ['id' => 'pm_live']))->assertOk()->assertJsonPath('ignored', true);

        $method = PaymentMethod::query()->where('provider_reference', 'pm_a')->firstOrFail();
        $this->assertSame([$mapped->id, $gateway->id, 'gateway', 'stripe'], [$method->customer_id, $method->payment_gateway_id, $method->origin, $method->provider]);
        $this->assertEquals(['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030], $method->card);
        $this->assertSame($method->id, $mapped->refresh()->invoiceSettings()['default_payment_method']);
        $this->assertSame($tagged->id, PaymentMethod::query()->where('provider_reference', 'pm_b')->value('customer_id'));
        $this->assertDatabaseHas('gateway_customers', ['payment_gateway_id' => $gateway->id, 'reference' => 'cus_stripe_B', 'customer_id' => $tagged->id]);
        $this->assertSame(0, PaymentMethod::withoutGlobalScopes()->whereIn('provider_reference', ['pm_x', 'pm_live'])->count());
        $this->assertSame(2, Event::query()->where('type', 'payment_method.attached')->count());
        $this->getJson("/v1/payment_methods/{$method->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('origin', 'gateway')->assertJsonPath('payment_gateway', $gateway->id)->assertJsonPath('provider_reference', 'pm_a');

        // The card updater replaced the card, then the customer removed it at Stripe; a late attached event changes nothing.
        $this->stripeObjects(['/v1/payment_methods/pm_a' => $this->card('pm_a', 'cus_stripe_A', ['last4' => '1881', 'exp_year' => 2033])]);
        $this->webhook($gateway, $this->event('evt_pm_u', 'payment_method.automatically_updated', ['id' => 'pm_a']))->assertOk();
        $this->assertSame(['1881', 2033], [$method->fresh()->card['last4'], $method->fresh()->card['exp_year']]);
        $this->assertSame('4242', Event::query()->where('type', 'payment_method.updated')->sole()->previous_attributes['card']['last4']);

        $this->stripeObjects(['/v1/payment_methods/pm_a' => $this->card('pm_a', null), '/v1/customers/cus_stripe_B' => ['id' => 'cus_stripe_B', 'deleted' => true]]);
        $this->webhook($gateway, $this->event('evt_pm_d', 'payment_method.detached', ['id' => 'pm_a']))->assertOk();
        $this->webhook($gateway, $attached + ['id' => 'evt_pm_a2'])->assertOk();
        $this->assertNotNull($method->fresh()->detached_at);
        $this->assertNull($mapped->refresh()->invoiceSettings()['default_payment_method']);
        $this->assertSame(1, Event::query()->where('type', 'payment_method.detached')->count());

        $this->webhook($gateway, $this->event('evt_cus_d', 'customer.deleted', ['id' => 'cus_stripe_B']))->assertOk();
        $this->assertDatabaseMissing('gateway_customers', ['reference' => 'cus_stripe_B']);
    }

    public function test_a_setup_session_saves_the_card_at_stripe_checkout_once_through_the_return_and_the_webhooks(): void
    {
        $gateway = $this->gateway();
        $customer = $this->makeCustomer();
        $this->answerSessions(['id' => 'cs_stripe_setup', 'url' => 'https://checkout.stripe.com/c/pay/cs_stripe_setup', 'livemode' => false]);

        $session = $this->postJson('/v1/checkout/sessions', [
            'mode' => 'setup', 'customer' => $customer->id, 'success_url' => 'https://shop.test/saved?s={CHECKOUT_SESSION_ID}', 'cancel_url' => 'https://shop.test/account',
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('mode', 'setup')->assertJsonPath('status', 'open')->assertJsonPath('payment_status', 'no_payment_required')
            ->assertJsonPath('url', 'https://checkout.stripe.com/c/pay/cs_stripe_setup')->assertJsonPath('payment_gateway', $gateway->id)->assertJsonPath('payment_method', null)->json('id');
        $token = CheckoutSession::query()->findOrFail($session)->secret;

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/checkout/sessions' && $r['mode'] === 'setup' && $r['customer'] === 'cus_stripe_1'
            && $r['payment_method_types'] === ['card'] && $r['success_url'] === url("/c/setup/{$token}") && $r['cancel_url'] === 'https://shop.test/account'
            && $r['metadata']['checkout_session'] === $session && $r['setup_intent_data']['metadata']['checkout_session'] === $session
            && $r->hasHeader('Idempotency-Key', "setup_{$session}") && ! isset($r['line_items']));

        $stripeSession = fn (string $status) => ['id' => 'cs_stripe_setup', 'mode' => 'setup', 'status' => $status, 'customer' => 'cus_stripe_1', 'metadata' => ['checkout_session' => $session],
            'setup_intent' => ['id' => 'seti_1', 'status' => $status === 'complete' ? 'succeeded' : 'requires_payment_method', 'usage' => 'off_session', 'customer' => 'cus_stripe_1',
                'payment_method' => $status === 'complete' ? $this->card('pm_s', 'cus_stripe_1') : null, 'metadata' => ['checkout_session' => $session]]];

        // Back without saving: nothing is saved, whatever the browser says.
        $this->stripeObjects(['/v1/checkout/sessions/cs_stripe_setup' => $stripeSession('open')]);
        $this->get("/c/setup/{$token}?status=complete")->assertRedirect('https://shop.test/account');
        $this->assertSame(0, PaymentMethod::query()->count());

        $this->stripeObjects([
            '/v1/checkout/sessions/cs_stripe_setup' => $stripeSession('complete'),
            '/v1/setup_intents/seti_1' => $stripeSession('complete')['setup_intent'],
            '/v1/payment_methods/pm_s' => $this->card('pm_s', 'cus_stripe_1'),
        ]);
        $this->get("/c/setup/{$token}")->assertRedirect("https://shop.test/saved?s={$session}");
        $this->webhook($gateway, $this->event('evt_s1', 'payment_method.attached', ['id' => 'pm_s']))->assertOk();
        $this->webhook($gateway, $this->event('evt_s2', 'setup_intent.succeeded', ['id' => 'seti_1']))->assertOk();
        $this->webhook($gateway, $this->event('evt_s3', 'checkout.session.completed', ['id' => 'cs_stripe_setup', 'mode' => 'setup']))->assertOk();
        $this->get("/c/setup/{$token}")->assertRedirect("https://shop.test/saved?s={$session}");

        $method = PaymentMethod::query()->sole();
        $this->assertSame([$customer->id, 'setup', 'pm_s', $gateway->id], [$method->customer_id, $method->origin, $method->provider_reference, $method->payment_gateway_id]);
        $this->assertSame($method->id, $customer->refresh()->invoiceSettings()['default_payment_method']);
        $this->getJson("/v1/checkout/sessions/{$session}?expand[]=payment_method", $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'complete')->assertJsonPath('url', null)->assertJsonPath('payment_method.id', $method->id);
        $this->assertSame([1, 1], [Event::query()->where('type', 'payment_method.attached')->count(), Event::query()->where('type', 'checkout.session.completed')->count()]);
        $this->get('/c/pay/'.$token)->assertStatus(410);

        // Card data is never accepted here, and a setup needs a connection that can open one.
        $this->postJson('/v1/checkout/sessions', ['mode' => 'setup', 'customer' => $customer->id, 'success_url' => 'https://shop.test/x', 'card' => ['number' => '4242424242424242']], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
        $gateway->update(['active' => false]);
        $this->postJson('/v1/checkout/sessions', ['mode' => 'setup', 'customer' => $customer->id, 'success_url' => 'https://shop.test/x'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_expiring_a_setup_session_closes_its_stripe_page_and_a_card_saved_there_later_is_ignored(): void
    {
        $gateway = $this->gateway();
        $customer = $this->makeCustomer();
        $open = function (string $reference) use ($customer): string {
            $this->answerSessions(['id' => $reference, 'url' => "https://checkout.stripe.com/c/pay/{$reference}", 'livemode' => false]);

            return $this->postJson('/v1/checkout/sessions', ['mode' => 'setup', 'customer' => $customer->id, 'success_url' => 'https://shop.test/saved'], $this->apiHeaders())->assertOk()->json('id');
        };
        $expireAt = function (array $expire, array $current = []): void {
            Http::swap(new Factory);
            Http::fake([
                self::API.'/v1/checkout/sessions/*/expire' => Http::response(...$expire),
                self::API.'/v1/checkout/sessions/*' => Http::response($current + ['livemode' => false]),
            ]);
        };

        $this->stripeObjects([]);
        $session = $open('cs_stripe_revoked');
        $expireAt([['id' => 'cs_stripe_revoked', 'status' => 'expired', 'livemode' => false]]);
        $this->postJson("/v1/checkout/sessions/{$session}/expire", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'expired');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/v1/checkout/sessions/cs_stripe_revoked/expire');

        $this->stripeObjects([
            '/v1/setup_intents/seti_late' => ['id' => 'seti_late', 'status' => 'succeeded', 'usage' => 'off_session', 'customer' => 'cus_stripe_1',
                'payment_method' => $this->card('pm_late', 'cus_stripe_1'), 'metadata' => ['checkout_session' => $session]],
        ]);
        $this->webhook($gateway, $this->event('evt_late', 'setup_intent.succeeded', ['id' => 'seti_late']))->assertOk();
        $this->assertSame(0, PaymentMethod::query()->count());

        // Already saved at Stripe: the merchant is told, and the session stays open for its webhook.
        $this->stripeObjects([]);
        $saved = $open('cs_stripe_saved');
        $expireAt([['error' => ['type' => 'invalid_request_error']], 400], ['id' => 'cs_stripe_saved', 'status' => 'complete']);
        $this->postJson("/v1/checkout/sessions/{$saved}/expire", [], $this->apiHeaders())->assertStatus(409)->assertJsonPath('error.code', 'checkout_session_not_open');
        $this->assertSame('open', CheckoutSession::query()->find($saved)->status);
    }

    public function test_the_portal_offers_add_a_card_through_a_setup_session_when_payment_method_changes_are_enabled(): void
    {
        $this->gateway();
        $customer = $this->makeCustomer();
        $this->answerSessions(['id' => 'cs_stripe_portal', 'url' => 'https://checkout.stripe.com/c/pay/cs_stripe_portal', 'livemode' => false]);
        $open = function (array $params = []) use ($customer): string {
            $url = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id] + $params, $this->apiHeaders())->assertOk()->json('url');

            return $this->get($url)->getCookie('portal_session')->getValue();
        };

        $cookie = $open();
        $this->withCookie('portal_session', $cookie)->get('/portal')->assertOk()->assertDontSee('Add a card');
        $this->withCookie('portal_session', $cookie)->post('/portal/payment_methods/setup')->assertRedirect('/portal');

        $configuration = $this->postJson('/v1/billing_portal/configurations', ['features' => ['payment_method_update' => ['enabled' => true]]], $this->apiHeaders())->json('id');
        $cookie = $open(['configuration' => $configuration]);
        $this->withCookie('portal_session', $cookie)->get('/portal')->assertOk()->assertSee('Add a card');
        $this->withCookie('portal_session', $cookie)->post('/portal/payment_methods/setup')->assertRedirect('https://checkout.stripe.com/c/pay/cs_stripe_portal');

        $this->assertDatabaseHas('checkout_sessions', ['mode' => 'setup', 'customer_id' => $customer->id, 'success_url' => url('/portal'), 'provider_reference' => 'cs_stripe_portal']);
    }

    protected function fakeEndpoints(array $listed, array $created = [], int $listStatus = 200): void
    {
        Http::swap(new Factory);
        Http::fake([self::API.'/v1/webhook_endpoints*' => function (HttpRequest $request) use ($listed, &$created, $listStatus) {
            return match ($request->method()) {
                'GET' => Http::response($listStatus === 200 ? ['object' => 'list', 'data' => $listed] : ['error' => ['type' => 'permission_error', 'message' => 'no']], $listStatus),
                'POST' => Http::response(array_shift($created) + ['object' => 'webhook_endpoint', 'livemode' => false]),
                'DELETE' => Http::response(['deleted' => true]),
            };
        }]);
    }

    public function test_a_connection_without_a_webhook_secret_registers_its_endpoint_at_stripe_and_removes_it_when_deleted(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $this->fakeEndpoints([['id' => 'we_other', 'url' => 'https://elsewhere.example.com/hook', 'metadata' => []]], [
            ['id' => 'we_1', 'secret' => 'whsec_registered_1'],
        ]);

        $created = $this->postJson('/v1/payment_gateways', ['driver' => 'stripe', 'credentials' => ['secret_key' => self::KEY]], $this->apiHeaders())->assertOk()
            ->assertJsonPath('webhook_registration.error', null)->assertJsonPath('webhook_registration.status', 'registered')
            ->assertJsonPath('webhook_registration.endpoint', 'we_1')->assertJsonPath('credentials.webhook_secret', '••••ed_1');
        $gateway = PaymentGateway::query()->findOrFail($created->json('id'));
        $this->assertStringNotContainsString('whsec_registered_1', $created->getContent());
        $this->assertStringNotContainsString('whsec_registered_1', json_encode(Event::query()->pluck('data')));

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/v1/webhook_endpoints'
            && $r['url'] === "https://billing.example.com/webhooks/gateways/{$gateway->id}" && $r['enabled_events'] === StripeDriver::WEBHOOK_EVENTS
            && $r['api_version'] === '2024-06-20' && $r['metadata'] === ['payment_gateway' => $gateway->id] && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'DELETE');
        $this->webhook($gateway, $this->event('evt_1', 'customer.created', []), secret: 'whsec_registered_1')->assertOk();

        // Registering again replaces our endpoint (its secret cannot be read back) and leaves other endpoints alone.
        $this->fakeEndpoints([['id' => 'we_1', 'url' => $gateway->webhookUrl(), 'metadata' => []], ['id' => 'we_other', 'url' => 'https://elsewhere.example.com/hook']], [['id' => 'we_2', 'secret' => 'whsec_registered_2']]);
        $this->postJson("/v1/payment_gateways/{$gateway->id}/register_webhook", [], $this->apiHeaders())->assertOk()->assertJsonPath('webhook_registration.endpoint', 'we_2');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === self::API.'/v1/webhook_endpoints/we_1');
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), 'we_other'));
        $this->webhook($gateway->fresh(), $this->event('evt_2', 'customer.created', []), secret: 'whsec_registered_1')->assertStatus(401);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment_gateway.webhook_registered', 'object_id' => $gateway->id]);

        $this->deleteJson("/v1/payment_gateways/{$gateway->id}", [], $this->apiHeaders())->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && $r->url() === self::API.'/v1/webhook_endpoints/we_2');
    }

    public function test_registration_is_skipped_for_a_typed_secret_and_a_refusal_or_local_url_is_stored_without_failing_the_connection(): void
    {
        $this->fakeEndpoints([], [['id' => 'we_1', 'secret' => 'whsec_registered_1']]);
        $connect = fn (array $credentials = []) => $this->postJson('/v1/payment_gateways', ['driver' => 'stripe', 'credentials' => $credentials + ['secret_key' => self::KEY]], $this->apiHeaders())->assertOk();

        $connect()->assertJsonPath('webhook_registration.status', 'failed')
            ->assertJsonPath('webhook_registration.error', fn (string $e) => str_contains($e, 'public https webhook URL'));
        config(['app.url' => 'https://billing.example.com']);
        $connect(['webhook_secret' => self::WHSEC])->assertJsonPath('webhook_registration', null)->assertJsonPath('credentials.webhook_secret', '••••cret');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'webhook_endpoints'));

        $this->fakeEndpoints([], listStatus: 403);
        $id = $connect(['secret_key' => 'rk_test_51RestrictedKey0001'])->assertJsonPath('webhook_registration.status', 'failed')
            ->assertJsonPath('webhook_registration.error', fn (string $e) => str_contains($e, 'write access to Webhook Endpoints'))->json('id');
        $this->postJson("/v1/payment_gateways/{$id}/register_webhook", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'webhook_registration_failed');
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment_gateway.webhook_registration_failed', 'object_id' => $id]);
    }

    public function test_a_new_key_registers_again_and_a_secret_typed_by_hand_takes_the_webhook_over(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $this->fakeEndpoints([], [['id' => 'we_1', 'secret' => 'whsec_registered_1']]);
        $id = $this->postJson('/v1/payment_gateways', ['driver' => 'stripe', 'credentials' => ['secret_key' => self::KEY]], $this->apiHeaders())->json('id');

        $this->fakeEndpoints([], [['id' => 'we_2', 'secret' => 'whsec_registered_2']]);
        $this->postJson("/v1/payment_gateways/{$id}", ['credentials' => ['secret_key' => 'sk_test_51OtherAccount0002']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('webhook_registration.endpoint', 'we_2');
        // The old endpoint belongs to the old key's account: it is removed with the old key.
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/we_1') && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/webhook_endpoints') && $r->hasHeader('Authorization', 'Bearer sk_test_51OtherAccount0002'));

        $this->postJson("/v1/payment_gateways/{$id}", ['name' => 'Renamed'], $this->apiHeaders())->assertJsonPath('webhook_registration.endpoint', 'we_2');

        // A new key that cannot register drops the old account's secret and endpoint: webhooks are refused, not trusted.
        $this->fakeEndpoints([], listStatus: 403);
        $this->postJson("/v1/payment_gateways/{$id}", ['credentials' => ['secret_key' => 'rk_test_51NoWebhookAccess03']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('webhook_registration.status', 'failed')->assertJsonPath('webhook_registration.endpoint', null)
            ->assertJsonPath('credentials.webhook_secret', null);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/we_2') && $r->hasHeader('Authorization', 'Bearer sk_test_51OtherAccount0002'));
        $this->webhook(PaymentGateway::query()->find($id), $this->event('evt_3', 'refund.updated', []), secret: 'whsec_registered_2')->assertStatus(401);

        $this->fakeEndpoints([], [['id' => 'we_3', 'secret' => 'whsec_registered_3']]);
        $this->postJson("/v1/payment_gateways/{$id}/register_webhook", [], $this->apiHeaders())->assertOk()->assertJsonPath('webhook_registration.endpoint', 'we_3');
        $this->postJson("/v1/payment_gateways/{$id}", ['credentials' => ['webhook_secret' => 'whsec_my_own_endpoint']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('webhook_registration', null);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/we_3'));
        $this->assertSame('whsec_my_own_endpoint', PaymentGateway::query()->find($id)->connection()->credential('webhook_secret'));
    }
}
