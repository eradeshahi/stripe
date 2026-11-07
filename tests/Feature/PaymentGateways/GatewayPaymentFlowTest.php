<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\ReportingService;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

class GatewayPaymentFlowTest extends TestCase
{
    private const SANDBOX = 'https://sandbox.acme-pay.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
    }

    private function gateway(array $credentials = [], array $attributes = []): PaymentGateway
    {
        return PaymentGateway::create($attributes + [
            'driver' => 'acme',
            'name' => 'Acme',
            'credentials' => $credentials + ['merchant_id' => 'm_1', 'api_key' => 'acme_secret_key_9876', 'webhook_secret' => 'whsec_acme'],
            'active' => true,
        ]);
    }

    private function openInvoice(array $price = []): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription(items: $this->makePrice($price))->id)->firstOrFail();
    }

    private function webhook(PaymentGateway $gateway, array $event, string $secret = 'whsec_acme')
    {
        $raw = json_encode($event);

        return $this->call('POST', "/webhooks/gateways/{$gateway->id}", [], [], [], $this->transformHeadersToServerVars([
            'Acme-Signature' => hash_hmac('sha256', $raw, $secret), 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    public function test_a_payment_redirects_to_the_gateway_and_the_return_is_settled_only_after_server_side_verification(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::response(['id' => 'acme_pay_1', 'url' => self::SANDBOX.'/pay/acme_pay_1']),
            self::SANDBOX.'/v1/payments/acme_pay_1/verify' => Http::sequence()
                ->push(['id' => 'acme_pay_1', 'status' => 'pending'])
                ->push(['id' => 'acme_pay_1', 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD', 'token' => 'acme_tok_1']),
        ]);

        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'return_url' => 'https://shop.test/done'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'requires_action')->assertJsonPath('provider', 'acme')
            ->assertJsonPath('payment_gateway', $gateway->id)->assertJsonPath('redirect_url', self::SANDBOX.'/pay/acme_pay_1')
            ->assertJsonMissingPath('return_token')->json();

        $token = Payment::query()->findOrFail($payment['id'])->return_token;
        $this->assertSame(48, strlen($token));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/v1/payments' && $r['amount'] === '10.00' && $r['currency'] === 'USD'
            && $r['callback_url'] === url("/pay/return/{$token}") && ! str_contains($r['callback_url'], $payment['id'])
            && $r->hasHeader('Authorization', 'Bearer acme_secret_key_9876') && $r->hasHeader('Idempotency-Key', $payment['id']));

        // The browser claims success, the gateway says pending: nothing is settled.
        $this->get("/pay/return/{$token}?ref=acme_pay_1&status=paid")->assertRedirect("https://shop.test/done?payment={$payment['id']}&payment_status=requires_action");
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);

        $this->get("/pay/return/{$token}?ref=acme_pay_1")->assertRedirect("https://shop.test/done?payment={$payment['id']}&payment_status=succeeded");
        $this->get("/pay/return/{$token}?ref=acme_pay_1")->assertRedirect();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        Http::assertSentCount(3);
        $this->assertDatabaseHas('payment_methods', ['provider' => 'acme', 'payment_gateway_id' => $gateway->id, 'provider_reference' => 'acme_tok_1', 'customer_id' => $invoice->customer_id]);
        $this->get('/pay/return/'.str_repeat('x', 48))->assertNotFound();
    }

    public function test_a_post_redirect_is_an_auto_submitting_form_and_the_bank_post_back_needs_no_csrf_token(): void
    {
        $this->gateway(['redirect' => 'post']);
        $invoice = $this->openInvoice();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::response(['id' => 'tok_9', 'url' => self::SANDBOX.'/OnlinePG', 'form' => ['Token' => 'tok_9']]),
            self::SANDBOX.'/v1/payments/tok_9/verify' => Http::response(['id' => 'tok_9', 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD']),
        ]);

        $this->get("/i/{$invoice->hosted_token}")->assertOk()->assertSee('action="'.url("/i/{$invoice->hosted_token}/pay").'"', false);
        $redirect = $this->post("/i/{$invoice->hosted_token}/pay")->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(url('/pay/redirect/'), $redirect);

        $page = $this->get($redirect)->assertOk()->assertSee('action="'.self::SANDBOX.'/OnlinePG"', false)->assertSee('name="Token" value="tok_9"', false);
        preg_match("/script-src 'nonce-([^']+)'/", (string) $page->headers->get('Content-Security-Policy'), $nonce);
        $page->assertSee('<script nonce="'.$nonce[1].'">', false);
        $this->get(strtok($redirect, '?'))->assertForbidden();

        $token = Payment::query()->firstOrFail()->return_token;
        $this->post("/pay/return/{$token}", ['ref' => 'tok_9', 'State' => 'OK'])
            ->assertRedirect(url("/i/{$invoice->hosted_token}").'?payment='.Payment::query()->value('id').'&payment_status=succeeded');
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_webhooks_are_authenticated_by_the_driver_replays_ignored_and_amounts_checked(): void
    {
        $gateway = $this->gateway();
        Http::fake([self::SANDBOX.'/v1/payments' => Http::sequence()->push(['id' => 'acme_a', 'url' => self::SANDBOX.'/a'])->push(['id' => 'acme_b', 'url' => self::SANDBOX.'/b'])]);
        $first = $this->openInvoice();
        $this->postJson('/v1/payments', ['invoice' => $first->id], $this->apiHeaders())->assertOk();
        $paid = ['id' => 'evt_1', 'type' => 'payment.updated', 'payment' => ['id' => 'acme_a', 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD']];

        $this->webhook($gateway, $paid, 'forged')->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        $this->webhook($gateway, $paid)->assertOk()->assertJsonMissingPath('ignored');
        $this->webhook($gateway, $paid)->assertOk();
        $this->webhook($gateway, ['id' => 'evt_2', 'type' => 'payment.updated', 'payment' => ['id' => 'not_ours', 'status' => 'paid', 'amount' => '1.00', 'currency' => 'USD']])
            ->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, ['id' => 'evt_3', 'type' => 'customer.created'])->assertOk()->assertJsonPath('ignored', true);

        $this->assertSame(InvoiceStatus::Paid, $first->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());

        // A mismatch nobody refunded is kept: failed, flagged for a refund, the invoice untouched, the replay ignored.
        $second = $this->openInvoice();
        $id = $this->postJson('/v1/payments', ['invoice' => $second->id], $this->apiHeaders())->assertOk()->json('id');
        $mismatch = ['id' => 'evt_4', 'type' => 'payment.updated', 'payment' => ['id' => 'acme_b', 'status' => 'paid', 'amount' => '9.99', 'currency' => 'USD']];
        $this->webhook($gateway, $mismatch)->assertOk();
        $this->webhook($gateway, $mismatch)->assertOk();

        $this->getJson("/v1/payments/{$id}", $this->apiHeaders())->assertJsonPath('status', 'failed')->assertJsonPath('failure_code', 'amount_mismatch')
            ->assertJsonPath('provider_details.reported_amount', 999)->assertJsonPath('provider_details.reported_currency', 'usd');
        $this->assertSame(InvoiceStatus::Open, $second->fresh()->status);
        $this->assertSame(0, $second->fresh()->attempt_count);
        $this->assertSame(1, Event::query()->where('type', 'payment.failed')->where('object_id', $id)->count());
        $this->assertSame(1, Event::query()->where('type', 'payment.requires_refund')->where('object_id', $id)->count());

        // A test-mode connection never sees live payments, and another account's id is unknown.
        $this->inMode(true, fn () => $this->assertSame(0, Payment::query()->count()));
        $this->post('/webhooks/gateways/pgw_nope', [], ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_renewals_charge_the_saved_method_through_the_connection_that_tokenized_it_and_wait_without_it(): void
    {
        $start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($start);
        $gateway = $this->gateway();
        Http::fake([self::SANDBOX.'/v1/charges' => Http::response(['id' => 'ch_1', 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD'])]);
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer, ['provider' => 'acme', 'payment_gateway_id' => $gateway->id, 'provider_reference' => 'acme_tok_7']);
        $customer->update(['invoice_settings' => ['default_payment_method' => $method->id]]);
        $subscription = $this->makeSubscription($customer, options: ['collection_method' => 'charge_automatically']);
        Invoice::query()->where('subscription_id', $subscription->id)->get()->each(fn (Invoice $i) => $i->isOpen() && app(InvoiceService::class)->markPaid($i, outOfBand: true));

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/v1/charges' && $r['token'] === 'acme_tok_7' && $r['amount'] === '10.00');
        $renewal = Invoice::query()->where('subscription_id', $subscription->id)->latest('created_at')->latest('id')->firstOrFail();
        $this->assertSame(InvoiceStatus::Paid, $renewal->status);
        $this->assertSame($gateway->id, Payment::query()->where('invoice_id', $renewal->id)->value('payment_gateway_id'));

        $gateway->update(['active' => false]);
        $this->travelTo($subscription->refresh()->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        Http::assertSentCount(1);
        $this->assertSame(InvoiceStatus::Open, Invoice::query()->where('subscription_id', $subscription->id)->latest('created_at')->latest('id')->firstOrFail()->status);
    }

    public function test_the_customer_or_the_api_chooses_between_several_gateways(): void
    {
        $first = $this->gateway(attributes: ['name' => 'Acme one']);
        $second = $this->gateway(attributes: ['name' => 'Acme two']);
        $this->gateway(attributes: ['name' => 'Acme off', 'active' => false]);
        Http::fake([self::SANDBOX.'/v1/payments' => fn () => Http::response(['id' => 'acme_'.uniqid('', true), 'url' => self::SANDBOX.'/x'])]);
        $invoice = $this->openInvoice();
        $headers = $this->apiHeaders();

        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $headers)->assertStatus(400)
            ->assertJsonPath('error.code', 'payment_gateway_unavailable')->assertJsonPath('error.param', 'payment_gateway');
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => 'pgw_unknown'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => $second->id], $headers)->assertOk()->assertJsonPath('payment_gateway', $second->id);

        $this->get("/i/{$invoice->hosted_token}")->assertOk()->assertSee('Acme one')->assertSee('Acme two')->assertDontSee('Acme off')
            ->assertSee('value="'.$first->id.'"', false);
        $this->post("/i/{$invoice->hosted_token}/pay", ['gateway' => $first->id])->assertRedirect(self::SANDBOX.'/x');
        $this->assertSame($first->id, Payment::query()->where('status', PaymentStatus::RequiresAction)->value('payment_gateway_id'));

        $second->update(['is_default' => true]);
        $this->postJson('/v1/payments', ['invoice' => $this->openInvoice()->id], $headers)->assertOk()->assertJsonPath('payment_gateway', $second->id);

        // Currency and minimum amount come from the driver: EUR is not collected, IRR needs at least 10000.
        $this->postJson('/v1/payments', ['invoice' => $this->openInvoice(['currency' => 'eur'])->id], $headers)->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson('/v1/payments', ['invoice' => $this->openInvoice(['currency' => 'irr', 'unit_amount' => 5000])->id], $headers)->assertStatus(400);
        Http::assertSentCount(3);
    }

    public function test_a_superseded_attempt_the_customer_paid_anyway_still_pays_the_open_invoice(): void
    {
        $first = $this->gateway(attributes: ['name' => 'Acme one']);
        $second = $this->gateway(attributes: ['name' => 'Acme two']);
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::sequence()->push(['id' => 'acme_old', 'url' => self::SANDBOX.'/old'])->push(['id' => 'acme_new', 'url' => self::SANDBOX.'/new']),
            self::SANDBOX.'/v1/payments/acme_old/verify' => Http::response(['id' => 'acme_old', 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD']),
        ]);
        $invoice = $this->openInvoice();
        $old = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => $first->id], $this->apiHeaders())->assertOk()->json('id');
        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'payment_gateway' => $second->id], $this->apiHeaders())->assertOk();
        $this->assertSame(PaymentStatus::Canceled, Payment::query()->findOrFail($old)->status);

        $this->get('/pay/return/'.Payment::query()->findOrFail($old)->return_token.'?ref=acme_old')->assertOk();

        $this->assertSame(PaymentStatus::Succeeded, Payment::query()->findOrFail($old)->status);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_refunds_are_issued_at_the_gateway_when_no_reference_is_given(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'acme', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => 'acme_paid', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        Http::fake([self::SANDBOX.'/v1/payments/acme_paid/refunds' => Http::sequence()
            ->push(['id' => 'rf_1', 'status' => 'refunded'])->push(['status' => 'declined', 'message' => 'Too late'])]);
        $url = "/v1/payments/{$payment->id}/refunds";

        $this->postJson($url, ['amount' => 1001], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'amount_too_large');
        $this->postJson($url, ['amount' => 400], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 'rf_1')->assertJsonPath('status', 'succeeded');
        $this->postJson($url, [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed');

        Http::assertSent(fn (HttpRequest $r) => $r['amount'] === '4.00');
        $this->assertSame(400, $payment->fresh()->refunded_amount);
    }

    public function test_an_unkept_mismatch_is_closed_by_refunding_what_the_gateway_collected(): void
    {
        $this->freezeSecond();
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::response(['id' => 'acme_m', 'url' => self::SANDBOX.'/m']),
            self::SANDBOX.'/v1/payments/acme_m/refunds' => Http::response(['id' => 'rf_m', 'status' => 'refunded']),
        ]);
        $id = $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()->json('id');
        $this->webhook($gateway, ['id' => 'evt_m', 'type' => 'payment.updated', 'payment' => ['id' => 'acme_m', 'status' => 'paid', 'amount' => '50000', 'currency' => 'IRR']])->assertOk();
        $url = "/v1/payments/{$id}/refunds";

        $this->getJson('/v1/payments?requires_refund=true', $this->apiHeaders())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.requires_refund_at', now()->getTimestamp());
        $this->actingAs(User::create(['name' => 'T', 'email' => 'admin@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin]));
        $other = Payment::create(['invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'acme', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Failed]);
        Livewire::test(ListPayments::class)->filterTable('requires_refund')
            ->assertCanSeeTableRecords([Payment::query()->findOrFail($id)])->assertCanNotSeeTableRecords([$other]);

        // The collected money is refundable in the reported currency, recorded by reference or issued at the gateway.
        $this->postJson($url, ['reference' => 'rf_hand', 'amount' => 50001], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'amount_too_large');
        $this->postJson($url, ['reference' => 'rf_hand', 'amount' => 20000], $this->apiHeaders())->assertOk()->assertJsonPath('currency', 'irr');
        $this->getJson("/v1/payments/{$id}", $this->apiHeaders())->assertJsonPath('refunded_amount', 20000)->assertJsonPath('requires_refund_at', now()->getTimestamp());
        $this->postJson($url, [], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 'rf_m')->assertJsonPath('amount', 30000);

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/acme_m/refunds') && $r['amount'] === '30000');
        $this->getJson("/v1/payments/{$id}", $this->apiHeaders())->assertJsonPath('status', 'failed')
            ->assertJsonPath('refunded_amount', 50000)->assertJsonPath('requires_refund_at', null);
        $this->getJson('/v1/payments?requires_refund=true', $this->apiHeaders())->assertJsonCount(0, 'data');
        $this->get("/dashboard/payments/{$id}")->assertOk()->assertDontSee('it was not refunded');
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame([], app(ReportingService::class)->revenueByMonth(now()->subMonth()->toImmutable(), now()->addDay()->toImmutable(), 'irr'));
    }

    public function test_money_the_merchant_reported_under_the_gateway_reference_is_the_same_money_for_flags_and_revenue(): void
    {
        $gateway = $this->gateway();
        Http::fake([self::SANDBOX.'/v1/payments' => Http::sequence()->push(['id' => 'acme_same', 'url' => self::SANDBOX.'/s'])->push(['id' => 'acme_other', 'url' => self::SANDBOX.'/o'])]);
        $paid = fn (string $id) => ['id' => "evt_{$id}", 'type' => 'payment.updated', 'payment' => ['id' => $id, 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD']];
        $same = $this->openInvoice();
        $sameId = $this->postJson('/v1/payments', ['invoice' => $same->id], $this->apiHeaders())->assertOk()->json('id');
        $other = $this->openInvoice();
        $otherId = $this->postJson('/v1/payments', ['invoice' => $other->id], $this->apiHeaders())->assertOk()->json('id');

        // The merchant reports the gateway's own reference for one invoice, an unrelated one for the other.
        $this->postJson("/v1/invoices/{$same->id}/pay", ['payment_reference' => 'acme_same'], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'paid');
        $this->postJson("/v1/invoices/{$other->id}/pay", ['payment_reference' => 'bank_transfer_7'], $this->apiHeaders())->assertOk();
        $this->webhook($gateway, $paid('acme_same'))->assertOk();
        $this->webhook($gateway, $paid('acme_other'))->assertOk();

        $this->assertSame([PaymentStatus::Succeeded, null], [Payment::query()->findOrFail($sameId)->status, Payment::query()->findOrFail($sameId)->requires_refund_at]);
        $this->assertNotNull(Payment::query()->findOrFail($otherId)->requires_refund_at);
        $this->assertSame([$otherId], Event::query()->where('type', 'payment.requires_refund')->pluck('object_id')->all());
        $this->assertSame([1, 1000], [$same->invoicePayments()->count(), $same->fresh()->amount_paid]);

        // Refunding the extra money returns what was never revenue; a refund of the reported money is a refund.
        $this->postJson("/v1/payments/{$otherId}/refunds", ['reference' => 'rf_extra'], $this->apiHeaders())->assertOk();
        $this->postJson("/v1/payments/{$sameId}/refunds", ['reference' => 'rf_same', 'amount' => 300], $this->apiHeaders())->assertOk();
        $row = collect(app(ReportingService::class)->revenueByMonth(now()->subDay()->toImmutable(), now()->addDay()->toImmutable(), 'usd'))->sole();
        $this->assertSame([2000, 300, 1700], [$row['gross'], $row['refunds'], $row['net']]);
        $this->assertNull(Payment::query()->findOrFail($otherId)->requires_refund_at);
    }

    public function test_a_report_under_the_gateway_reference_for_less_than_it_collected_flags_the_difference_until_refunded(): void
    {
        $gateway = $this->gateway();
        $references = ['acme_part', 'acme_rest', 'acme_over'];
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::sequence()->push(['id' => 'acme_part', 'url' => self::SANDBOX.'/1'])
                ->push(['id' => 'acme_rest', 'url' => self::SANDBOX.'/2'])->push(['id' => 'acme_over', 'url' => self::SANDBOX.'/3']),
            self::SANDBOX.'/v1/payments/acme_part/refunds' => Http::sequence()->push(['id' => 'rf_p1', 'status' => 'refunded'])->push(['id' => 'rf_p2', 'status' => 'refunded']),
        ]);
        $invoices = $ids = [];

        foreach ($references as $reference) {
            $invoices[$reference] = $this->openInvoice();
            $ids[$reference] = $this->postJson('/v1/payments', ['invoice' => $invoices[$reference]->id], $this->apiHeaders())->assertOk()->json('id');
        }

        // 600 of the 1000 under the gateway's reference; 400 elsewhere then 600 under it; 300 elsewhere then 1000 under it (700 due, 300 to the balance).
        $pay = fn (string $reference, string $as, int $amount) => $this->postJson("/v1/invoices/{$invoices[$reference]->id}/pay", ['payment_reference' => $as, 'amount' => $amount], $this->apiHeaders())->assertOk();
        $pay('acme_part', 'acme_part', 600);
        $pay('acme_rest', 'bank_1', 400);
        $pay('acme_rest', 'acme_rest', 600);
        $pay('acme_over', 'bank_2', 300);
        $pay('acme_over', 'acme_over', 1000)->assertJsonPath('status', 'paid');

        foreach ($references as $reference) {
            $this->webhook($gateway, ['id' => "evt_{$reference}", 'type' => 'payment.updated', 'payment' => ['id' => $reference, 'status' => 'paid', 'amount' => '10.00', 'currency' => 'USD']])->assertOk();
        }

        $payments = collect($ids)->map(fn (string $id) => Payment::query()->findOrFail($id));
        $this->assertSame(['acme_part' => 400, 'acme_rest' => 400, 'acme_over' => null], $payments->map(fn (Payment $p) => $p->provider_details['over_collected_amount'] ?? null)->all());
        $this->assertSame(['acme_part' => true, 'acme_rest' => true, 'acme_over' => false], $payments->map(fn (Payment $p) => $p->status === PaymentStatus::Succeeded && $p->requires_refund_at !== null)->all());
        $this->assertEqualsCanonicalizing([$ids['acme_part'], $ids['acme_rest']], Event::query()->where('type', 'payment.requires_refund')->pluck('object_id')->all());
        $this->assertSame([1, 400], [$invoices['acme_part']->invoicePayments()->count(), $invoices['acme_part']->fresh()->amount_remaining]);

        // Refunding the 400 at the gateway clears the flag; that money was never in the ledger, so revenue keeps its 600.
        $url = "/v1/payments/{$ids['acme_part']}/refunds";
        $this->postJson($url, ['amount' => 300], $this->apiHeaders())->assertOk();
        $this->assertNotNull($payments['acme_part']->fresh()->requires_refund_at);
        $this->postJson($url, ['amount' => 100], $this->apiHeaders())->assertOk();
        $this->assertNull($payments['acme_part']->fresh()->requires_refund_at);
        $this->getJson("/v1/payments/{$ids['acme_part']}", $this->apiHeaders())->assertJsonPath('provider_details.over_collected_amount', 400)->assertJsonPath('refunded_amount', 400);

        $customer = $invoices['acme_part']->customer_id;
        $row = collect(app(ReportingService::class)->topCustomers(now()->subDay()->toImmutable(), now()->addDay()->toImmutable(), 'usd'))->firstWhere('customer', $customer);
        $this->assertSame([600, 0, 600], [$row['gross'], $row['refunds'], $row['net']]);
    }
}
