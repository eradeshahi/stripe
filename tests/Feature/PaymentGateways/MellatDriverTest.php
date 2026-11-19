<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\Drivers\MellatDriver;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Gateways\FakesSoap;
use Tests\TestCase;

class MellatDriverTest extends TestCase
{
    use FakesSoap;

    private const TEST = 'https://sandbox.bpm.shaparak.ir/pgwchannel/services/pgw';

    private const LIVE = 'https://bpm.shaparak.ir/pgwchannel/services/pgw';

    private const CREDENTIALS = ['terminal_id' => '7654321', 'username' => 'mellat-user-x', 'password' => 'mellat-secret-pw'];

    private const AMOUNT = 250000;

    private const SALE = '161234567890';

    /** @var array<string, string> answers per SOAP operation */
    private array $answers = [];

    private int $refs = 0;

    private int $bankStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.sandbox.real_gateways' => ['mellat']]); // a bank-issued test terminal, not the simulator

        $this->travelTo('2026-11-07 10:00:00');
        Http::fake([self::TEST => function (HttpRequest $request) {
            [$operation] = self::soapCall($request);
            $answer = $this->answers[$operation] ?? ($operation === 'bpPayRequest' ? '0,RF'.++$this->refs : '0');

            return $this->bankStatus === 200 ? self::soapResponse($operation, "<return>{$answer}</return>") : Http::response('<fault/>', $this->bankStatus);
        }]);
    }

    private function gateway(array $attributes = []): PaymentGateway
    {
        return PaymentGateway::create($attributes + ['driver' => 'mellat', 'name' => 'Mellat', 'credentials' => self::CREDENTIALS, 'active' => true]);
    }

    private function invoice(): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription(items: $this->makePrice(['currency' => 'irr', 'unit_amount' => self::AMOUNT]))->id)->firstOrFail();
    }

    /** @return array{0: Payment, 1: string} */
    private function start(Invoice $invoice): array
    {
        $id = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'return_url' => 'https://shop.test/done'], $this->apiHeaders())->assertOk()->json('id');
        $payment = Payment::query()->findOrFail($id);

        return [$payment, "/pay/return/{$payment->return_token}"];
    }

    private function postBack(Payment $payment, array $overrides = []): array
    {
        return $overrides + ['RefId' => $payment->provider_reference, 'ResCode' => '0', 'SaleOrderId' => $payment->provider_details['order_id'], 'SaleReferenceId' => self::SALE, 'CardHolderPan' => '610433******1234', 'FinalAmount' => (string) self::AMOUNT];
    }

    /** @return list<string> the SOAP operations sent, in order */
    private function operations(): array
    {
        return Http::recorded()->map(fn ($pair) => self::soapCall($pair[0])[0])->values()->all();
    }

    private function sentWith(string $operation, array $params): void
    {
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST && self::soapCall($r) === [$operation, $params]);
    }

    private function saleParams(Payment $payment): array
    {
        $order = $payment->provider_details['order_id'];

        return ['terminalId' => '7654321', 'userName' => 'mellat-user-x', 'userPassword' => 'mellat-secret-pw', 'orderId' => $order, 'saleOrderId' => $order, 'saleReferenceId' => self::SALE];
    }

    public function test_the_pay_request_is_sent_and_the_customer_goes_to_startpay_with_a_post_form(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->assertSame(PaymentStatus::RequiresAction, $payment->status);
        $this->assertSame('RF1', $payment->provider_reference);
        $this->assertMatchesRegularExpression('/^\d{1,19}$/', $payment->provider_details['order_id']);
        $this->sentWith('bpPayRequest', [
            'terminalId' => '7654321', 'userName' => 'mellat-user-x', 'userPassword' => 'mellat-secret-pw', 'orderId' => $payment->provider_details['order_id'],
            'amount' => (string) self::AMOUNT, 'localDate' => '20261107', 'localTime' => '133000', 'additionalData' => "Invoice {$invoice->number}",
            'callBackUrl' => url($return), 'payerId' => '0',
        ]);
        $this->assertEquals(['method' => 'POST', 'url' => 'https://sandbox.bpm.shaparak.ir/pgwchannel/startpay.mellat', 'fields' => ['RefId' => 'RF1']], $payment->redirect);
        $this->get($payment->redirect_url)->assertOk()->assertSee('name="RefId" value="RF1"', false);
    }

    public function test_a_verified_and_settled_return_pays_the_invoice_once_and_a_replay_calls_nothing(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->post($return, $this->postBack($payment))->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=succeeded");
        $this->post($return, $this->postBack($payment))->assertRedirect();

        $this->sentWith('bpVerifyRequest', $this->saleParams($payment));
        $this->sentWith('bpSettleRequest', $this->saleParams($payment));
        $this->assertSame(['bpPayRequest', 'bpVerifyRequest', 'bpSettleRequest'], $this->operations());
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(self::SALE, $payment->fresh()->provider_details['sale_reference_id']);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
    }

    public function test_a_canceled_return_is_not_verified_a_decline_counts_and_a_forged_success_settles_nothing(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$canceled, $return] = $this->start($invoice);
        $this->post($return, $this->postBack($canceled, ['ResCode' => '17', 'SaleReferenceId' => '']))->assertRedirect("https://shop.test/done?payment={$canceled->id}&payment_status=canceled");
        $this->assertSame(0, $invoice->fresh()->attempt_count);

        [$declined, $return] = $this->start($invoice);
        $this->post($return, $this->postBack($declined, ['ResCode' => '415', 'SaleReferenceId' => '']));
        $this->assertSame('declined', $declined->fresh()->failure_code);
        $this->assertSame(1, $invoice->fresh()->attempt_count);
        $this->assertNotContains('bpVerifyRequest', $this->operations());

        [$forged, $return] = $this->start($invoice);
        $this->answers['bpVerifyRequest'] = '421';
        $this->post($return, $this->postBack($forged))->assertRedirect("https://shop.test/done?payment={$forged->id}&payment_status=failed");
        $this->assertNotContains('bpSettleRequest', $this->operations());
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_post_back_naming_another_ref_id_or_order_is_ignored(): void
    {
        $this->gateway();
        [$payment, $return] = $this->start($this->invoice());

        $this->post($return, $this->postBack($payment, ['RefId' => 'RF999']));
        $this->post($return, $this->postBack($payment, ['SaleOrderId' => '123']));

        $this->assertSame(['bpPayRequest'], $this->operations());
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        $this->assertArrayNotHasKey('sale_reference_id', $payment->fresh()->provider_details);
    }

    public function test_an_amount_mismatch_or_a_failed_settle_is_reversed_and_never_pays_the_invoice(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->post($return, $this->postBack($payment, ['FinalAmount' => (string) (self::AMOUNT - 10000)]));

        $this->sentWith('bpReversalRequest', $this->saleParams($payment));
        $this->assertSame(['bpPayRequest', 'bpVerifyRequest', 'bpReversalRequest'], $this->operations());
        $this->assertSame('amount_mismatch', $payment->fresh()->failure_code);
        $this->assertSame(0, Event::query()->where('type', 'payment.requires_refund')->count());

        [$second, $return] = $this->start($invoice);
        $this->answers = ['bpSettleRequest' => '46', 'bpReversalRequest' => '48'];
        $this->post($return, $this->postBack($second));
        $this->assertSame('settle_failed_not_reversed', $second->fresh()->failure_code);
        $this->assertNotNull($second->fresh()->requires_refund_at);
        $this->assertTrue($second->fresh()->isRefundable());
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_lost_verify_is_repeated_by_reconciliation_and_already_verified_and_settled_count_as_paid(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);
        [$never] = $this->start($this->invoice());

        $this->bankStatus = 500;
        $this->post($return, $this->postBack($payment))->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        $this->assertSame(self::SALE, $payment->fresh()->provider_details['sale_reference_id']);

        $this->bankStatus = 200;
        $this->answers = ['bpVerifyRequest' => '43', 'bpSettleRequest' => '45'];
        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->sentWith('bpSettleRequest', $this->saleParams($payment));
        // Nothing is asked for the payment the bank never posted back.
        $this->assertSame(['bpPayRequest', 'bpPayRequest', 'bpVerifyRequest', 'bpVerifyRequest', 'bpSettleRequest'], $this->operations());
        $this->assertSame(PaymentStatus::RequiresAction, $never->fresh()->status);
    }

    public function test_a_refused_pay_request_fails_and_only_rials_are_collected(): void
    {
        $this->gateway();
        $this->answers['bpPayRequest'] = '21';

        $this->postJson('/v1/payments', ['invoice' => $this->invoice()->id], $this->apiHeaders())->assertOk()->assertJsonPath('failure_code', 'mellat_21');

        $usd = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $this->postJson('/v1/payments', ['invoice' => $usd->id], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_test_and_live_connections_use_different_bank_hosts(): void
    {
        $test = $this->gateway();
        $live = $this->inMode(true, fn () => $this->gateway(['name' => 'Mellat live']));
        $liveInvoice = $this->inMode(true, fn () => $this->invoice());
        Http::fake([self::LIVE => self::soapResponse('bpPayRequest', '<return>0,LIVE1</return>')]);

        $this->postJson('/v1/payments', ['invoice' => $liveInvoice->id], $this->apiHeaders(true))->assertOk()
            ->assertJsonPath('payment_gateway', $live->id)->assertJsonPath('provider_reference', 'LIVE1');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::LIVE);
        Http::assertSentCount(1);

        [$payment] = $this->start($this->invoice());
        $this->assertSame($test->id, $payment->payment_gateway_id);
        $this->assertSame('RF1', $payment->provider_reference);
    }

    public function test_credentials_never_reach_api_output_events_or_logs(): void
    {
        Log::spy();
        $gateway = $this->gateway();
        [$payment, $return] = $this->start($this->invoice());
        $this->post($return, $this->postBack($payment));

        $output = $this->getJson('/v1/payment_gateways', $this->apiHeaders())->assertOk()->getContent()
            .$this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->getContent()
            .$this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->assertJsonMissingPath('return_token')->getContent()
            .Event::query()->get()->toJson().Payment::query()->get()->toJson();

        foreach (self::CREDENTIALS as $value) {
            $this->assertStringNotContainsString($value, $output);
        }
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_definition_is_translated_and_declares_what_mellat_can_do(): void
    {
        $definition = MellatDriver::definition();

        $this->assertSame(['redirect', 'return_verify'], array_map(fn ($c) => $c->value, $definition->capabilities));
        $this->assertSame(['irr'], $definition->currencies);
        $this->assertSame(['terminal_id', 'username', 'password'], array_map(fn ($f) => $f->name, $definition->credentials));

        app()->setLocale('fa');
        $this->assertSame('ملت (به‌پرداخت)', MellatDriver::definition()->label);
    }
}
