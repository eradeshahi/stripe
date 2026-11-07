<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\Drivers\PaypalDriver;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Refund;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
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

    private function gateway(): PaymentGateway
    {
        return PaymentGateway::create([
            'driver' => 'paypal', 'name' => 'PayPal', 'active' => true,
            'credentials' => ['client_id' => 'AclientId', 'client_secret' => self::SECRET, 'webhook_id' => 'WH-1'],
        ]);
    }

    private function openInvoice(array $price = []): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription(items: $this->makePrice($price))->id)->firstOrFail();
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
}
