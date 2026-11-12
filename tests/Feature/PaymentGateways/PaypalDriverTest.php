<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\Drivers\PaypalDriver;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PaypalDriverTest extends TestCase
{
    private const API = 'https://api-m.sandbox.paypal.com';

    private const SECRET = 'EPaypalClientSecret_9876';

    private const ACCESS = 'A21AAaccesstoken_1234';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers.paypal' => PaypalDriver::class]);
    }

    private function gateway(array $credentials = []): PaymentGateway
    {
        return PaymentGateway::create([
            'driver' => 'paypal', 'name' => 'PayPal', 'active' => true,
            'credentials' => $credentials + ['client_id' => 'AclientId', 'client_secret' => self::SECRET, 'webhook_id' => 'WH-1'],
        ]);
    }

    private function openInvoice(array $price = [], bool $auto = false): Invoice
    {
        $options = $auto ? ['collection_method' => 'charge_automatically'] : [];

        return Invoice::query()->where('subscription_id', $this->makeSubscription(items: $this->makePrice($price), options: $options)->id)->firstOrFail();
    }

    /** A charge_automatically subscription whose first invoice is paid, renewing with a saved PayPal vault id. */
    private function vaultedSubscription(PaymentGateway $gateway, string $vaultId = 'VAULT-1'): Subscription
    {
        $customer = $this->makeCustomer();
        $method = $this->makePaymentMethod($customer, ['provider' => 'paypal', 'payment_gateway_id' => $gateway->id, 'provider_reference' => $vaultId]);
        $customer->update(['invoice_settings' => ['default_payment_method' => $method->id]]);
        $subscription = $this->makeSubscription($customer, options: ['collection_method' => 'charge_automatically']);
        Invoice::query()->where('subscription_id', $subscription->id)->get()->each(fn (Invoice $i) => $i->isOpen() && app(InvoiceService::class)->markPaid($i, outOfBand: true));

        return $subscription;
    }

    private function latestInvoice(Subscription $subscription): Invoice
    {
        return Invoice::query()->where('subscription_id', $subscription->id)->latest('created_at')->latest('id')->firstOrFail();
    }

    private function vaultedOrder(string $id = 'ORD-1', string $value = '10.00'): array
    {
        return $this->order($id, 'COMPLETED', $this->capture('COMPLETED', $value)) + ['payment_source' => ['paypal' => [
            'email_address' => 'jenny@example.com', 'account_id' => 'PAYERID1', 'name' => ['given_name' => 'Jenny', 'surname' => 'Rosen'],
            'attributes' => ['vault' => ['id' => 'VAULT-1', 'status' => 'VAULTED', 'customer' => ['id' => 'PPCUST-1']]],
        ]]];
    }

    private function token(string $api = self::API): array
    {
        return [$api.'/v1/oauth2/token' => Http::response(['access_token' => self::ACCESS, 'expires_in' => 32400])];
    }

    /** A fresh set of stubs per call (the first matching stub wins), the OAuth token endpoint always answering. */
    private function fake(array $stubs): void
    {
        Http::swap(new Factory);
        Http::fake($stubs + $this->token() + $this->token('https://api-m.paypal.com'));
    }

    private function order(string $id, string $status, ?array $capture = null): array
    {
        return ['id' => $id, 'status' => $status, 'purchase_units' => [['payments' => ['captures' => $capture ? [$capture] : []]]]];
    }

    private function capture(string $status = 'COMPLETED', string $value = '10.00', string $currency = 'USD'): array
    {
        return ['id' => 'CAP-1', 'status' => $status, 'amount' => ['currency_code' => $currency, 'value' => $value]];
    }

    /** Starts a payment for $invoice; returns [payment id, return token]. */
    private function start(Invoice $invoice, string $order = 'ORD-1'): array
    {
        $this->fake([self::API.'/v2/checkout/orders' => Http::response([
            'id' => $order, 'status' => 'PAYER_ACTION_REQUIRED',
            'links' => [['rel' => 'self', 'href' => self::API.'/v2/checkout/orders/'.$order], ['rel' => 'payer-action', 'href' => "https://www.sandbox.paypal.com/checkoutnow?token={$order}"]],
        ], 201)]);

        $id = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'return_url' => 'https://shop.test/done'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'requires_action')->assertJsonPath('provider', 'paypal')
            ->assertJsonPath('redirect_url', "https://www.sandbox.paypal.com/checkoutnow?token={$order}")->json('id');

        return [$id, Payment::query()->findOrFail($id)->return_token];
    }

    private function webhook(PaymentGateway $gateway, array $event, bool $valid = true, ?string $raw = null, array $stubs = [])
    {
        $this->fake($stubs + [self::API.'/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => $valid ? 'SUCCESS' : 'FAILURE'])]);
        $raw ??= json_encode($event);

        return $this->call('POST', "/webhooks/gateways/{$gateway->id}", [], [], [], $this->transformHeadersToServerVars([
            'PAYPAL-TRANSMISSION-ID' => 'tx-1', 'PAYPAL-TRANSMISSION-TIME' => '2026-11-01T10:00:00Z', 'PAYPAL-TRANSMISSION-SIG' => 'sig', 'PAYPAL-CERT-URL' => 'https://api.paypal.com/cert.pem',
            'PAYPAL-AUTH-ALGO' => 'SHA256withRSA', 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw);
    }

    private function captureEvent(string $id, string $type, array $capture, string $order = 'ORD-1'): array
    {
        return ['id' => $id, 'event_type' => $type, 'resource' => $capture + ['supplementary_data' => ['related_ids' => ['order_id' => $order]]]];
    }

    public function test_an_order_is_created_the_customer_redirected_and_the_capture_on_return_settles_the_invoice_once(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        [$paymentId, $returnToken] = $this->start($invoice);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders' && $r->hasHeader('Authorization', 'Bearer '.self::ACCESS)
            && $r->hasHeader('PayPal-Request-Id', $paymentId) && $r['intent'] === 'CAPTURE'
            && $r['purchase_units'][0]['amount'] === ['currency_code' => 'USD', 'value' => '10.00'] && $r['purchase_units'][0]['custom_id'] === $paymentId
            && $r['payment_source']['paypal']['experience_context']['return_url'] === url("/pay/return/{$returnToken}")
            && $r['payment_source']['paypal']['experience_context']['cancel_url'] === 'https://shop.test/done');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v1/oauth2/token' && $r->hasHeader('Authorization', 'Basic '.base64_encode('AclientId:'.self::SECRET)) && $r['grant_type'] === 'client_credentials');

        $this->fake([self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture()), 201)]);

        // A browser pointing at another order, or nothing at all, settles nothing.
        $this->get("/pay/return/{$returnToken}?token=ORD-OTHER&PayerID=P1")->assertRedirect("https://shop.test/done?payment={$paymentId}&payment_status=requires_action");
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/capture'));
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);

        $this->get("/pay/return/{$returnToken}?token=ORD-1&PayerID=P1")->assertRedirect("https://shop.test/done?payment={$paymentId}&payment_status=succeeded");
        $this->get("/pay/return/{$returnToken}?token=ORD-1&PayerID=P1")->assertRedirect();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame('ORD-1', Payment::query()->find($paymentId)->provider_reference);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        Http::assertSentCount(1);
    }

    public function test_return_outcomes_decline_already_captured_not_approved_and_voided(): void
    {
        $this->gateway();
        $declined = $this->openInvoice();
        [$id, $token] = $this->start($declined, 'ORD-D');
        $this->fake([self::API.'/v2/checkout/orders/ORD-D/capture' => Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']]], 422)]);
        $this->get("/pay/return/{$token}?token=ORD-D")->assertRedirect("https://shop.test/done?payment={$id}&payment_status=failed");
        $this->assertSame(InvoiceStatus::Open, $declined->fresh()->status);
        $this->assertSame('instrument_declined', Payment::query()->find($id)->failure_code);

        $already = $this->openInvoice();
        [$id, $token] = $this->start($already, 'ORD-A');
        $this->fake([
            self::API.'/v2/checkout/orders/ORD-A/capture' => Http::response(['details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]], 422),
            self::API.'/v2/checkout/orders/ORD-A' => Http::response($this->order('ORD-A', 'COMPLETED', $this->capture())),
        ]);
        $this->get("/pay/return/{$token}?token=ORD-A")->assertRedirect("https://shop.test/done?payment={$id}&payment_status=succeeded");
        $this->assertSame(InvoiceStatus::Paid, $already->fresh()->status);

        $waiting = $this->openInvoice();
        [$id, $token] = $this->start($waiting, 'ORD-N');
        $this->fake([
            self::API.'/v2/checkout/orders/ORD-N/capture' => Http::response(['details' => [['issue' => 'ORDER_NOT_APPROVED']]], 422),
            self::API.'/v2/checkout/orders/ORD-N' => Http::response($this->order('ORD-N', 'CREATED')),
        ]);
        $this->get("/pay/return/{$token}?token=ORD-N")->assertRedirect("https://shop.test/done?payment={$id}&payment_status=requires_action");

        $voided = $this->openInvoice();
        [$id, $token] = $this->start($voided, 'ORD-V');
        $this->fake([
            self::API.'/v2/checkout/orders/ORD-V/capture' => Http::response(['details' => [['issue' => 'ORDER_NOT_APPROVED']]], 422),
            self::API.'/v2/checkout/orders/ORD-V' => Http::response($this->order('ORD-V', 'VOIDED')),
        ]);
        $this->get("/pay/return/{$token}?token=ORD-V")->assertRedirect("https://shop.test/done?payment={$id}&payment_status=canceled");
        $this->assertSame(InvoiceStatus::Open, $voided->fresh()->status);
    }

    public function test_a_capture_for_another_amount_is_refunded_and_never_pays_the_invoice(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        [$id, $token] = $this->start($invoice);
        $this->fake([
            self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture('COMPLETED', '9.99')), 201),
            self::API.'/v2/payments/captures/CAP-1/refund' => Http::sequence()->push(['name' => 'INTERNAL_SERVER_ERROR'], 500)->push(['id' => 'RF-1', 'status' => 'COMPLETED'], 201),
        ]);

        // PayPal refuses the refund at first: nothing is decided, the reload repeats it.
        $this->get("/pay/return/{$token}?token=ORD-1")->assertRedirect("https://shop.test/done?payment={$id}&payment_status=requires_action");
        $this->get("/pay/return/{$token}?token=ORD-1")->assertRedirect("https://shop.test/done?payment={$id}&payment_status=failed");

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/payments/captures/CAP-1/refund');
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame('amount_mismatch', Payment::query()->find($id)->failure_code);
    }

    public function test_webhooks_are_verified_by_paypal_with_the_raw_event_and_settle_once(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        $this->start($invoice);
        $completed = $this->captureEvent('WH-EVT-1', 'PAYMENT.CAPTURE.COMPLETED', $this->capture());
        $raw = '{"id":"WH-EVT-1","event_type":"PAYMENT.CAPTURE.COMPLETED","resource":'.json_encode($completed['resource']).',"empty":{}}';

        $this->webhook($gateway, $completed, valid: false)->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);

        $this->webhook($gateway, $completed, raw: $raw)->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/verify-webhook-signature') && $r->hasHeader('Authorization', 'Bearer '.self::ACCESS)
            && str_contains($r->body(), '"webhook_event":'.$raw.'}') && $r['webhook_id'] === 'WH-1' && $r['transmission_id'] === 'tx-1'
            && $r['cert_url'] === 'https://api.paypal.com/cert.pem' && $r['auth_algo'] === 'SHA256withRSA');
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);

        $this->webhook($gateway, $completed)->assertOk();
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());

        $this->webhook($gateway, $this->captureEvent('WH-EVT-2', 'PAYMENT.CAPTURE.REFUNDED', ['id' => 'RF-9', 'status' => 'COMPLETED']))->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, $this->captureEvent('WH-EVT-3', 'PAYMENT.CAPTURE.COMPLETED', $this->capture(), 'ORD-NOT-OURS'))->assertOk()->assertJsonPath('ignored', true);

        // Without a webhook id nothing can be authenticated.
        $gateway->update(['credentials' => ['client_id' => 'AclientId', 'client_secret' => self::SECRET]]);
        $this->webhook($gateway->fresh(), $completed)->assertStatus(401);
    }

    public function test_a_denied_capture_fails_the_payment_and_a_wrong_webhook_amount_is_refunded(): void
    {
        $gateway = $this->gateway();
        $denied = $this->openInvoice();
        [$deniedId] = $this->start($denied, 'ORD-D');
        $this->webhook($gateway, $this->captureEvent('E-D', 'PAYMENT.CAPTURE.DENIED', ['id' => 'CAP-D', 'status' => 'DENIED'], 'ORD-D'))->assertOk();
        $this->assertSame(PaymentStatus::Failed, Payment::query()->find($deniedId)->status);
        $this->assertSame(InvoiceStatus::Open, $denied->fresh()->status);

        $wrong = $this->openInvoice();
        [$wrongId] = $this->start($wrong, 'ORD-W');
        $this->fake([self::API.'/v2/payments/captures/CAP-1/refund' => Http::response(['id' => 'RF-1', 'status' => 'COMPLETED'], 201),
            self::API.'/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'])]);
        $raw = json_encode($this->captureEvent('E-W', 'PAYMENT.CAPTURE.COMPLETED', $this->capture('COMPLETED', '1.00'), 'ORD-W'));
        $this->call('POST', "/webhooks/gateways/{$gateway->id}", [], [], [], $this->transformHeadersToServerVars([
            'PAYPAL-TRANSMISSION-ID' => 'tx', 'PAYPAL-TRANSMISSION-TIME' => 't', 'PAYPAL-TRANSMISSION-SIG' => 's', 'PAYPAL-CERT-URL' => 'https://api.paypal.com/c', 'PAYPAL-AUTH-ALGO' => 'a', 'Content-Type' => 'application/json',
        ]), $raw)->assertOk();

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/captures/CAP-1/refund'));
        $this->assertSame(InvoiceStatus::Open, $wrong->fresh()->status);
        $this->assertSame('amount_mismatch', Payment::query()->find($wrongId)->failure_code);
    }

    public function test_reconciliation_captures_an_order_the_customer_approved_but_never_returned_from(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        [$paymentId] = $this->start($invoice);
        [$waitingId] = $this->start($this->openInvoice(), 'ORD-2');
        $this->fake([
            self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture()), 201),
            self::API.'/v2/checkout/orders/ORD-1' => Http::response($this->order('ORD-1', 'APPROVED')),
            self::API.'/v2/checkout/orders/ORD-2' => Http::response($this->order('ORD-2', 'PAYER_ACTION_REQUIRED')),
        ]);

        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/v2/checkout/orders/ORD-1/capture' && $r->hasHeader('PayPal-Request-Id', $paymentId));
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders/ORD-2/capture');
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(PaymentStatus::RequiresAction, Payment::query()->findOrFail($waitingId)->status);
    }

    public function test_refunds_find_the_capture_of_the_order_and_send_an_exact_amount(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        [$id, $token] = $this->start($invoice);
        $this->fake([self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture()), 201)]);
        $this->get("/pay/return/{$token}?token=ORD-1");

        $this->fake([
            self::API.'/v2/checkout/orders/ORD-1' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture())),
            self::API.'/v2/payments/captures/CAP-1/refund' => Http::sequence()->push(['id' => 'RF-1', 'status' => 'COMPLETED'], 201)
                ->push(['id' => 'RF-2', 'status' => 'PENDING'], 201)->push(['details' => [['issue' => 'CAPTURE_FULLY_REFUNDED']]], 422),
        ]);
        $url = "/v1/payments/{$id}/refunds";

        $this->postJson($url, ['amount' => 400], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 'RF-1')->assertJsonPath('status', 'succeeded');
        $this->postJson($url, ['amount' => 100], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 'RF-2')->assertJsonPath('status', 'pending');
        $this->postJson($url, [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/refund') && $r['amount'] === ['currency_code' => 'USD', 'value' => '4.00']
            && $r->hasHeader('PayPal-Request-Id', "refund_{$id}_1000_400"));
        $this->assertSame(400, Payment::query()->find($id)->refunded_amount);
    }

    public function test_zero_decimal_and_whole_unit_currencies_are_sent_without_a_fraction(): void
    {
        $this->gateway();
        $this->start($this->openInvoice(['currency' => 'jpy', 'unit_amount' => 1500]), 'ORD-J');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders' && $r['purchase_units'][0]['amount'] === ['currency_code' => 'JPY', 'value' => '1500']);

        $this->start($this->openInvoice(['currency' => 'huf', 'unit_amount' => 250000]), 'ORD-H');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders' && $r['purchase_units'][0]['amount'] === ['currency_code' => 'HUF', 'value' => '2500']);

        $this->postJson('/v1/payments', ['invoice' => $this->openInvoice(['currency' => 'huf', 'unit_amount' => 250050])->id], $this->apiHeaders())
            ->assertJsonPath('status', 'failed')->assertJsonPath('failure_code', 'amount_not_supported');
        $this->postJson('/v1/payments', ['invoice' => $this->openInvoice(['currency' => 'irr', 'unit_amount' => 50000])->id], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_a_live_connection_uses_the_live_host_and_test_mode_never_sees_its_payments(): void
    {
        $live = $this->inMode(true, fn () => PaymentGateway::create([
            'driver' => 'paypal', 'name' => 'Live PayPal', 'credentials' => ['client_id' => 'LiveId', 'client_secret' => 'LiveSecret_1'],
        ]));
        $invoice = $this->inMode(true, fn () => $this->openInvoice());
        $this->fake(['https://api-m.paypal.com/v2/checkout/orders' => Http::response([
            'id' => 'ORD-L', 'links' => [['rel' => 'payer-action', 'href' => 'https://www.paypal.com/checkoutnow?token=ORD-L']],
        ], 201)]);

        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders(true))->assertOk()->assertJsonPath('payment_gateway', $live->id)->assertJsonPath('livemode', true);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api-m.paypal.com/v1/oauth2/token' && $r->hasHeader('Authorization', 'Basic '.base64_encode('LiveId:LiveSecret_1')));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'sandbox'));
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(1, $this->inMode(true, fn () => Payment::query()->count()));
    }

    public function test_credentials_and_tokens_never_reach_api_output_events_or_failures(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        [$id, $token] = $this->start($invoice);
        $this->getJson("/v1/payments/{$id}", $this->apiHeaders())->assertOk();
        $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('credentials.client_secret', '••••9876')->assertJsonPath('credentials.client_id', 'AclientId');

        $dumps = [json_encode(Event::query()->get()->toArray()), json_encode(Payment::query()->get()->makeVisible('return_token')->toArray()),
            $this->getJson("/v1/payments/{$id}", $this->apiHeaders())->getContent(), $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->getContent()];
        foreach ($dumps as $dump) {
            $this->assertStringNotContainsString(self::SECRET, $dump);
            $this->assertStringNotContainsString(self::ACCESS, $dump);
        }

        // PayPal refusing the credentials fails the payment without echoing anything it sent or received.
        $other = $this->openInvoice();
        $gateway->update(['credentials' => ['client_id' => 'AclientId', 'client_secret' => 'Another_secret_5555']]);
        $this->fake([self::API.'/v1/oauth2/token' => Http::response(['error' => 'invalid_client', 'error_description' => 'Client Authentication failed'], 401)]);
        $failed = $this->postJson('/v1/payments', ['invoice' => $other->id], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'failed');
        $this->assertStringNotContainsString('Another_secret_5555', $failed->getContent());
        $this->assertStringNotContainsString('Client Authentication', $failed->getContent());
    }

    public function test_refunds_and_reversals_made_at_paypal_are_mirrored_once_and_status_changes_update_them(): void
    {
        $gateway = $this->gateway();
        [$id, $token] = $this->start($this->openInvoice());
        $this->fake([self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture()), 201)]);
        $this->get("/pay/return/{$token}?token=ORD-1");

        $refund = fn (string $id, string $status, string $value = '3.00', array $extra = []) => $extra + [
            'id' => $id, 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => $value],
            'links' => [['rel' => 'self', 'href' => self::API."/v2/payments/refunds/{$id}"], ['rel' => 'up', 'href' => self::API.'/v2/payments/captures/CAP-1']],
        ];
        $capture = Http::response(['id' => 'CAP-1', 'supplementary_data' => ['related_ids' => ['order_id' => 'ORD-1']]]);
        $send = function (string $event, string $type, array $resource) use ($gateway, $capture) {
            return $this->webhook($gateway, ['id' => $event, 'event_type' => $type, 'resource' => $resource], stubs: [self::API.'/v2/payments/captures/CAP-1' => $capture]);
        };

        $send('WH-R1', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-D1', 'COMPLETED'))->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && $r->url() === self::API.'/v2/payments/captures/CAP-1' && $r->hasHeader('Authorization', 'Bearer '.self::ACCESS));
        $send('WH-R1', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-D1', 'COMPLETED'))->assertOk();
        $send('WH-R2', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-D1', 'COMPLETED'))->assertOk();

        $this->assertSame(1, Refund::query()->where('reference', 'RF-D1')->count());
        $this->assertSame(300, Payment::query()->find($id)->refunded_amount);
        $this->assertSame(1, Event::query()->where('type', 'payment.refunded')->count());

        // A refund we issued is the same reference; a pending one completes later; the order id may come with the event.
        $this->fake([
            self::API.'/v2/checkout/orders/ORD-1' => Http::response($this->order('ORD-1', 'COMPLETED', $this->capture())),
            self::API.'/v2/payments/captures/CAP-1/refund' => Http::response(['id' => 'RF-OWN', 'status' => 'COMPLETED'], 201),
        ]);
        $this->postJson("/v1/payments/{$id}/refunds", ['amount' => 100], $this->apiHeaders())->assertOk()->assertJsonPath('reference', 'RF-OWN');
        $send('WH-R3', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-OWN', 'COMPLETED', '1.00'))->assertOk();
        $send('WH-R4', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-P', 'PENDING', '2.00', ['supplementary_data' => ['related_ids' => ['order_id' => 'ORD-1']]]))->assertOk();
        $this->assertSame(2, Refund::query()->where('status', 'succeeded')->count());
        $this->assertSame(400, Payment::query()->find($id)->refunded_amount);

        $send('WH-R5', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-P', 'COMPLETED', '2.00'))->assertOk();
        $this->assertSame(600, Payment::query()->find($id)->refunded_amount);

        // A completed refund PayPal reports FAILED later is reversed once.
        $send('WH-R5b', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-P', 'FAILED', '2.00'))->assertOk();
        $send('WH-R5c', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-P', 'CANCELLED', '2.00'))->assertOk();
        $this->assertSame(400, Payment::query()->find($id)->refunded_amount);
        $this->assertSame(1, Event::query()->where('type', 'refund.failed')->count());

        $send('WH-R6', 'PAYMENT.CAPTURE.REVERSED', $refund('RV-1', 'REVERSED', '4.00'))->assertOk();
        $this->assertSame(800, Payment::query()->find($id)->refunded_amount);
        $this->assertSame(4, Refund::query()->count());

        // A refund of an order that is not ours, or beyond what is left, changes nothing.
        $this->webhook($gateway, ['id' => 'WH-R7', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => $refund('RF-X', 'COMPLETED', '1.00', ['links' => [['rel' => 'up', 'href' => self::API.'/v2/payments/captures/CAP-9']]])],
            stubs: [self::API.'/v2/payments/captures/CAP-9' => Http::response(['id' => 'CAP-9', 'supplementary_data' => ['related_ids' => ['order_id' => 'ORD-NOT-OURS']]])])
            ->assertOk()->assertJsonPath('ignored', true);
        $send('WH-R8', 'PAYMENT.CAPTURE.REFUNDED', $refund('RF-BIG', 'COMPLETED', '5.00'))->assertOk();
        $this->assertSame(4, Refund::query()->count());
    }

    public function test_a_vaulting_connection_saves_the_paypal_account_on_the_first_automatic_payment_only(): void
    {
        $logged = [];
        EventBus::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.json_encode($e->context);
        });
        $gateway = $this->gateway(['vault' => 'on']);
        $invoice = $this->openInvoice(auto: true);
        [$paymentId, $returnToken] = $this->start($invoice);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders' && $r->hasHeader('PayPal-Request-Id', $paymentId)
            && $r['payment_source']['paypal']['attributes'] === ['vault' => ['store_in_vault' => 'ON_SUCCESS', 'usage_type' => 'MERCHANT', 'customer_type' => 'CONSUMER']]
            && $r['payment_source']['paypal']['experience_context']['return_url'] === url("/pay/return/{$returnToken}"));

        $this->fake([self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($this->vaultedOrder(), 201)]);
        $this->get("/pay/return/{$returnToken}?token=ORD-1")->assertRedirect("https://shop.test/done?payment={$paymentId}&payment_status=succeeded");

        $method = PaymentMethod::query()->where('provider_reference', 'VAULT-1')->firstOrFail();
        $payment = Payment::query()->findOrFail($paymentId);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(['paypal', $gateway->id, $invoice->customer_id, 'external'], [$method->provider, $method->payment_gateway_id, $method->customer_id, $method->type]);
        $this->assertSame(['name' => 'Jenny Rosen', 'email' => 'jenny@example.com'], $method->billing_details);
        $this->assertSame($method->id, Customer::query()->find($invoice->customer_id)->invoiceSettings()['default_payment_method']);
        $this->assertSame($method->id, Subscription::query()->find($invoice->subscription_id)->default_payment_method);
        $this->assertSame([$method->id, 'PPCUST-1'], [$payment->payment_method_id, $payment->provider_details['paypal_customer_id']]);

        // The vault id is shown only as the payment method's provider_reference; credentials and the OAuth token nowhere.
        $this->getJson("/v1/payment_methods/{$method->id}", $this->apiHeaders())->assertOk()->assertJsonPath('provider_reference', 'VAULT-1');
        $paymentSide = json_encode([$logged, $this->getJson("/v1/payments/{$paymentId}", $this->apiHeaders())->json(), Event::query()->where('type', 'like', 'payment.%')->get()->toArray()]);
        $this->assertStringNotContainsString('VAULT-1', $paymentSide);
        $everything = json_encode([$paymentSide, Event::query()->get()->toArray(), $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->json()]);
        $this->assertStringNotContainsString(self::SECRET, $everything);
        $this->assertStringNotContainsString(self::ACCESS, $everything);

        // send_invoice invoices, and connections without the vault option, open plain checkouts as before.
        $this->start($this->openInvoice(), 'ORD-S');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders' && ! isset($r['payment_source']['paypal']['attributes']));
        $gateway->update(['credentials' => ['client_id' => 'AclientId', 'client_secret' => self::SECRET]]);
        $this->start($this->openInvoice(auto: true), 'ORD-O');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/v2/checkout/orders' && ! isset($r['payment_source']['paypal']['attributes']));
    }

    public function test_renewals_charge_the_vault_id_off_session_once_and_declines_and_payer_action_enter_dunning(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        $gateway = $this->gateway(['vault' => 'on']);
        $subscription = $this->vaultedSubscription($gateway);
        $orders = self::API.'/v2/checkout/orders';
        $this->fake([$orders => Http::response($this->order('ORD-R1', 'COMPLETED', $this->capture()), 201)]);

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        app(BillingEngine::class)->run();

        $renewal = $this->latestInvoice($subscription);
        $paymentId = Payment::query()->where('invoice_id', $renewal->id)->value('id');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === $orders && $r->hasHeader('Authorization', 'Bearer '.self::ACCESS)
            && $r->hasHeader('PayPal-Request-Id', $paymentId) && $r['intent'] === 'CAPTURE' && $r['payment_source'] === ['paypal' => ['vault_id' => 'VAULT-1']]
            && $r['purchase_units'][0]['amount'] === ['currency_code' => 'USD', 'value' => '10.00'] && $r['purchase_units'][0]['custom_id'] === $paymentId);
        $this->assertSame(1, Http::recorded(fn (HttpRequest $r) => $r->url() === $orders)->count());
        $this->assertSame(InvoiceStatus::Paid, $renewal->status);
        $this->assertSame('ORD-R1', Payment::query()->find($paymentId)->provider_reference);

        // PayPal's webhook for that capture arrives later and settles nothing twice.
        $this->webhook($gateway, $this->captureEvent('WH-RN', 'PAYMENT.CAPTURE.COMPLETED', $this->capture(), 'ORD-R1'))->assertOk();
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        $this->assertSame(1, Payment::query()->where('invoice_id', $renewal->id)->count());

        $this->fake([$orders => Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']]], 422)]);
        $this->travelTo($subscription->refresh()->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        $declined = $this->latestInvoice($subscription);
        $this->assertSame(InvoiceStatus::Open, $declined->status);
        $this->assertSame('instrument_declined', $declined->last_payment_error['code']);
        $this->assertNotNull($declined->next_payment_attempt);

        // The retry needs the payer at PayPal: it cannot be charged now.
        $this->fake([$orders => Http::response(['id' => 'ORD-R3', 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-R3']]])]);
        $this->travelTo($declined->next_payment_attempt->addMinute());
        app(BillingEngine::class)->run();
        $this->assertSame('authentication_required', $declined->fresh()->last_payment_error['code']);
        $this->assertSame(PaymentStatus::Failed, Payment::query()->where('provider_reference', 'ORD-R3')->value('status'));
        $this->assertSame(InvoiceStatus::Open, $declined->fresh()->status);

        $this->fake([$orders => Http::response($this->order('ORD-R4', 'COMPLETED', $this->capture()), 201)]);
        $this->travelTo($declined->fresh()->next_payment_attempt->addMinute());
        app(BillingEngine::class)->run();
        $this->assertSame(InvoiceStatus::Paid, $declined->fresh()->status);

        // With the vault option removed the connection is checkout-only again: renewals wait, PayPal is not called.
        $gateway->update(['credentials' => ['client_id' => 'AclientId', 'client_secret' => self::SECRET, 'webhook_id' => 'WH-1']]);
        $this->fake([]);
        $this->travelTo($subscription->refresh()->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        Http::assertNothingSent();
        $this->assertSame(InvoiceStatus::Open, $this->latestInvoice($subscription)->status);
    }

    public function test_a_vault_token_deleted_at_paypal_detaches_its_payment_method_once(): void
    {
        $gateway = $this->gateway(['vault' => 'on']);
        $subscription = $this->vaultedSubscription($gateway);
        $method = PaymentMethod::query()->where('provider_reference', 'VAULT-1')->firstOrFail();
        $other = $this->gateway(['client_id' => 'OtherId', 'webhook_id' => 'WH-2', 'vault' => 'on']);
        $foreign = $this->makePaymentMethod($this->makeCustomer(), ['provider' => 'paypal', 'payment_gateway_id' => $other->id, 'provider_reference' => 'VAULT-2']);
        $deleted = fn (string $id, string $token) => ['id' => $id, 'event_type' => 'VAULT.PAYMENT-TOKEN.DELETED', 'resource' => ['id' => $token, 'customer' => ['id' => 'PPCUST-1']]];

        $this->webhook($gateway, $deleted('WH-V1', 'VAULT-1'), valid: false)->assertStatus(401);
        $this->assertNull($method->fresh()->detached_at);

        $this->webhook($gateway, $deleted('WH-V1', 'VAULT-1'))->assertOk();
        $this->webhook($gateway, $deleted('WH-V1', 'VAULT-1'))->assertOk();
        $this->webhook($gateway, $deleted('WH-V2', 'VAULT-2'))->assertOk();

        $this->assertNotNull($method->fresh()->detached_at);
        $this->assertNull($method->fresh()->customer_id);
        $this->assertNull($foreign->fresh()->detached_at);
        $this->assertNull(Customer::query()->find($subscription->customer_id)->invoiceSettings()['default_payment_method']);
        $this->assertSame(1, Event::query()->where('type', 'payment_method.detached')->count());

        // The renewal then waits for the customer or the merchant's report.
        $this->fake([]);
        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();
        Http::assertNothingSent();
        $this->assertSame(InvoiceStatus::Open, $this->latestInvoice($subscription)->status);
    }

    public function test_a_vault_token_created_at_paypal_is_saved_on_the_customer_its_paypal_customer_was_mapped_to(): void
    {
        $gateway = $this->gateway(['vault' => 'on']);
        $invoice = $this->openInvoice(auto: true);
        [$paymentId, $returnToken] = $this->start($invoice);
        // PayPal is still creating the vault: the payment settles, the PayPal customer is remembered, nothing is saved yet.
        $approved = $this->vaultedOrder();
        $approved['payment_source']['paypal']['attributes']['vault'] = ['id' => 'VAULT-9', 'status' => 'APPROVED', 'customer' => ['id' => 'PPCUST-1']];
        $this->fake([self::API.'/v2/checkout/orders/ORD-1/capture' => Http::response($approved, 201)]);
        $this->get("/pay/return/{$returnToken}?token=ORD-1")->assertRedirect("https://shop.test/done?payment={$paymentId}&payment_status=succeeded");
        $this->assertSame(0, PaymentMethod::query()->count());
        $this->assertDatabaseHas('gateway_customers', ['payment_gateway_id' => $gateway->id, 'reference' => 'PPCUST-1', 'customer_id' => $invoice->customer_id]);

        $created = fn (string $id, string $token) => ['id' => $id, 'event_type' => 'VAULT.PAYMENT-TOKEN.CREATED', 'resource' => ['id' => $token]];
        $vault = fn (string $token, string $customer, array $source) => [self::API."/v3/vault/payment-tokens/{$token}" => Http::response(['id' => $token, 'customer' => ['id' => $customer], 'payment_source' => $source])];
        $paypal = ['paypal' => ['email_address' => 'jenny@example.com', 'name' => ['given_name' => 'Jenny', 'surname' => 'Rosen']]];

        $this->webhook($gateway, $created('WH-C1', 'VAULT-9'), stubs: $vault('VAULT-9', 'PPCUST-1', $paypal))->assertOk()->assertJsonMissingPath('ignored');
        $this->webhook($gateway, $created('WH-C1', 'VAULT-9'), stubs: $vault('VAULT-9', 'PPCUST-1', $paypal))->assertOk();
        // A PayPal customer nobody mapped, and a vaulted card (renewals charge PayPal accounts only), are ignored.
        $this->webhook($gateway, $created('WH-C2', 'VAULT-X'), stubs: $vault('VAULT-X', 'PPCUST-X', $paypal))->assertOk()->assertJsonPath('ignored', true);
        $this->webhook($gateway, $created('WH-C3', 'VAULT-C'), stubs: $vault('VAULT-C', 'PPCUST-1', ['card' => ['brand' => 'VISA', 'last_digits' => '4242']]))->assertOk()->assertJsonPath('ignored', true);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && $r->url() === self::API.'/v3/vault/payment-tokens/VAULT-C' && $r->hasHeader('Authorization', 'Bearer '.self::ACCESS));

        $method = PaymentMethod::query()->sole();
        $this->assertSame(['VAULT-9', 'paypal', 'external', $gateway->id, 'gateway', $invoice->customer_id], [$method->provider_reference, $method->provider, $method->type, $method->payment_gateway_id, $method->origin, $method->customer_id]);
        $this->assertSame(['name' => 'Jenny Rosen', 'email' => 'jenny@example.com'], $method->billing_details);
        $this->assertSame($method->id, Customer::query()->find($invoice->customer_id)->invoiceSettings()['default_payment_method']);
        $this->assertSame(1, Event::query()->where('type', 'payment_method.attached')->count());
    }

    public function test_vaulted_renewals_stay_on_their_own_connection_and_mode(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        $live = $this->inMode(true, fn () => PaymentGateway::create([
            'driver' => 'paypal', 'name' => 'Live PayPal', 'credentials' => ['client_id' => 'LiveId', 'client_secret' => 'LiveSecret_1', 'vault' => 'on'],
        ]));
        $liveSubscription = $this->inMode(true, fn () => $this->vaultedSubscription($live, 'VAULT-L'));
        $testSubscription = $this->vaultedSubscription($this->gateway(['vault' => 'on']), 'VAULT-T');
        $this->fake([
            'https://api-m.paypal.com/v2/checkout/orders' => Http::response($this->order('ORD-L', 'COMPLETED', $this->capture()), 201),
            self::API.'/v2/checkout/orders' => Http::response($this->order('ORD-T', 'COMPLETED', $this->capture()), 201),
        ]);

        // A test-mode payment method can never name the live connection.
        $this->assertThrows(fn () => $this->makePaymentMethod($this->makeCustomer(), ['provider' => 'paypal', 'payment_gateway_id' => $live->id, 'provider_reference' => 'VAULT-X']));

        $this->travelTo($liveSubscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        $sent = fn (string $host, string $vault) => Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), $host) && str_contains($r->body(), $vault))->count();
        $this->assertSame([1, 0, 1, 0], [$sent('https://api-m.paypal.com/', 'VAULT-L'), $sent('https://api-m.paypal.com/', 'VAULT-T'), $sent(self::API, 'VAULT-T'), $sent(self::API, 'VAULT-L')]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api-m.paypal.com/v1/oauth2/token' && $r->hasHeader('Authorization', 'Basic '.base64_encode('LiveId:LiveSecret_1')));
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API) && $r->hasHeader('Authorization', 'Basic '.base64_encode('LiveId:LiveSecret_1')));
        $this->assertSame(InvoiceStatus::Paid, $this->inMode(true, fn () => $this->latestInvoice($liveSubscription)->status));
        $this->assertSame(InvoiceStatus::Paid, $this->latestInvoice($testSubscription)->status);
        $this->assertSame(['ORD-T'], Payment::query()->whereNotNull('provider_reference')->pluck('provider_reference')->all());
    }

    public function test_a_connection_without_a_webhook_id_creates_its_webhook_in_the_paypal_app_and_removes_it_when_deleted(): void
    {
        config(['app.url' => 'https://billing.example.com']);
        $hooks = fn (array $listed, string $created) => [self::API.'/v1/notifications/webhooks*' => fn (HttpRequest $r) => match ($r->method()) {
            'GET' => Http::response(['webhooks' => $listed]),
            'POST' => Http::response(['id' => $created, 'url' => $r['url']], 201),
            'DELETE' => Http::response(null, 204),
        }];

        $this->fake($hooks([], 'WH-AUTO-1'));
        $id = $this->postJson('/v1/payment_gateways', ['driver' => 'paypal', 'credentials' => ['client_id' => 'AclientId', 'client_secret' => self::SECRET]], $this->apiHeaders())->assertOk()
            ->assertJsonPath('webhook_registration.status', 'registered')->assertJsonPath('credentials.webhook_id', 'WH-AUTO-1')->json('id');
        $url = "https://billing.example.com/webhooks/gateways/{$id}";
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/v1/notifications/webhooks' && $r['url'] === $url
            && $r['event_types'] === array_map(fn ($name) => ['name' => $name], PaypalDriver::WEBHOOK_EVENTS) && $r->hasHeader('Authorization', 'Bearer '.self::ACCESS));

        $gateway = PaymentGateway::query()->findOrFail($id);
        $this->webhook($gateway, ['id' => 'WH-EVT-1', 'event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => []])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/verify-webhook-signature') && $r['webhook_id'] === 'WH-AUTO-1');

        // PayPal refuses a second webhook for the same URL: the existing one is deleted first.
        $this->fake($hooks([['id' => 'WH-AUTO-1', 'url' => $url], ['id' => 'WH-OTHER', 'url' => 'https://shop.example.com/paypal']], 'WH-AUTO-2'));
        $this->postJson("/v1/payment_gateways/{$id}/register_webhook", [], $this->apiHeaders())->assertOk()->assertJsonPath('credentials.webhook_id', 'WH-AUTO-2');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v1/notifications/webhooks/WH-AUTO-1'));
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), 'WH-OTHER'));

        $this->deleteJson("/v1/payment_gateways/{$id}", [], $this->apiHeaders())->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v1/notifications/webhooks/WH-AUTO-2'));

        Http::swap(new Factory);
        Http::fake([self::API.'/v1/oauth2/token' => Http::response(['error' => 'invalid_client'], 401)]);
        $this->postJson('/v1/payment_gateways', ['driver' => 'paypal', 'credentials' => ['client_id' => 'Awrong', 'client_secret' => 'nope']], $this->apiHeaders())->assertOk()
            ->assertJsonPath('webhook_registration.status', 'failed')->assertJsonPath('webhook_registration.error', 'PayPal refused the client ID or secret, or is unavailable.')
            ->assertJsonPath('credentials.webhook_id', null);
    }
}
