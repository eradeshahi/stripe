<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\Drivers\ParsianDriver;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Gateways\FakesSoap;
use Tests\TestCase;

class ParsianDriverTest extends TestCase
{
    use FakesSoap;

    private const TEST = 'https://sandbox.pec.shaparak.ir';

    private const LIVE = 'https://pec.shaparak.ir';

    private const SALE = '/NewIPGServices/Sale/SaleService.asmx';

    private const CONFIRM = '/NewIPGServices/Confirm/ConfirmService.asmx';

    private const REVERSE = '/NewIPGServices/Reverse/ReversalService.asmx';

    private const PIN = 'parsian-pin-0123456789';

    private const AMOUNT = 250000;

    /** @var array<string, string> Status answered per SOAP operation */
    private array $status = [];

    private int $tokens = 0;

    private int $bankStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.sandbox.real_gateways' => ['parsian']]); // a bank-issued test terminal, not the simulator

        Http::fake([self::TEST.'/*' => function (HttpRequest $request) {
            [$operation] = self::soapCall($request);
            $status = $this->status[$operation] ?? '0';
            $inner = match ($operation) {
                'SalePaymentRequest' => '<Token>'.($status === '0' ? 1000 + ++$this->tokens : 0).'</Token><Message>ok</Message>',
                'ConfirmPayment' => '<RRN>778899</RRN><CardNumberMasked>603799******1234</CardNumberMasked>',
                default => '<Message>ok</Message>',
            };

            return $this->bankStatus === 200 ? self::soapResponse($operation, "<{$operation}Result><Status>{$status}</Status>{$inner}</{$operation}Result>") : Http::response('<fault/>', $this->bankStatus);
        }]);
    }

    private function gateway(array $attributes = []): PaymentGateway
    {
        return PaymentGateway::create($attributes + ['driver' => 'parsian', 'name' => 'Parsian', 'credentials' => ['pin' => self::PIN], 'active' => true]);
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
        return $overrides + ['Token' => $payment->provider_reference, 'OrderId' => $payment->provider_details['order_id'], 'TerminalNo' => '44001122', 'RRN' => '778899', 'status' => '0', 'Amount' => '250,000', 'STraceNo' => '123456'];
    }

    /** @return list<string> */
    private function operations(): array
    {
        return Http::recorded()->map(fn ($pair) => self::soapCall($pair[0])[0])->values()->all();
    }

    private function sentWith(string $path, string $operation, array $params): void
    {
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST.$path && self::soapCall($r) === [$operation, $params]
            && $r->header('SOAPAction')[0] === '"https://pec.Shaparak.ir/NewIPGServices/'.match ($operation) {
                'SalePaymentRequest' => 'Sale/SaleService', 'ConfirmPayment' => 'Confirm/ConfirmService', default => 'Reversal/ReversalService',
            }."/{$operation}\"");
    }

    public function test_the_sale_request_is_sent_and_the_customer_goes_to_the_bank_by_get(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        $invoice->forceFill(['customer_phone' => '+98 912 345 6789'])->save();
        [$payment, $return] = $this->start($invoice);

        $this->sentWith(self::SALE, 'SalePaymentRequest', [
            'LoginAccount' => self::PIN, 'Amount' => (string) self::AMOUNT, 'OrderId' => $payment->provider_details['order_id'],
            'CallBackUrl' => url($return), 'AdditionalData' => "Invoice {$invoice->number}", 'Originator' => '09123456789',
        ]);
        $this->assertSame(PaymentStatus::RequiresAction, $payment->status);
        $this->assertSame('1001', $payment->provider_reference);
        $this->assertSame(self::TEST.'/NewIPG/?Token=1001', $payment->redirect_url);
    }

    public function test_a_confirmed_return_pays_the_invoice_once_and_a_replay_calls_nothing(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->post($return, $this->postBack($payment))->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=succeeded");
        $this->post($return, $this->postBack($payment))->assertRedirect();

        $this->sentWith(self::CONFIRM, 'ConfirmPayment', ['LoginAccount' => self::PIN, 'Token' => '1001']);
        $this->assertSame(['SalePaymentRequest', 'ConfirmPayment'], $this->operations());
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame('778899', $payment->fresh()->provider_details['rrn']);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
    }

    public function test_a_canceled_return_is_not_confirmed_a_decline_counts_and_a_forged_success_settles_nothing(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$canceled, $return] = $this->start($invoice);
        $this->post($return, $this->postBack($canceled, ['status' => '-138', 'RRN' => '0']))->assertRedirect("https://shop.test/done?payment={$canceled->id}&payment_status=canceled");
        $this->assertSame(0, $invoice->fresh()->attempt_count);

        [$declined, $return] = $this->start($invoice);
        $this->post($return, $this->postBack($declined, ['status' => '-1', 'RRN' => '0']));
        $this->assertSame('declined', $declined->fresh()->failure_code);
        $this->assertSame(1, $invoice->fresh()->attempt_count);
        $this->assertNotContains('ConfirmPayment', $this->operations());

        [$forged, $return] = $this->start($invoice);
        $this->status['ConfirmPayment'] = '-1531';
        $this->post($return, $this->postBack($forged))->assertRedirect("https://shop.test/done?payment={$forged->id}&payment_status=failed");
        $this->assertSame('verification_failed', $forged->fresh()->failure_code);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_post_back_naming_another_token_or_order_is_ignored(): void
    {
        $this->gateway();
        [$payment, $return] = $this->start($this->invoice());

        $this->post($return, $this->postBack($payment, ['Token' => '9999']));
        $this->post($return, $this->postBack($payment, ['OrderId' => '42']));

        $this->assertSame(['SalePaymentRequest'], $this->operations());
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
    }

    public function test_a_return_waits_for_the_verification_already_running_and_asks_the_bank_nothing(): void
    {
        $this->gateway();
        [$payment, $return] = $this->start($this->invoice());
        config(['billing.payments.verify_lock_wait' => 0]);

        // Another return of this payment is being verified: a tampered second one must not reach the bank beside it.
        $lock = Cache::lock("payment-verify:{$payment->id}", 60);
        $this->assertTrue($lock->get());
        $this->post($return, $this->postBack($payment, ['Amount' => '1']));
        $lock->release();

        $this->assertSame(['SalePaymentRequest'], $this->operations());
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
    }

    public function test_an_amount_that_differs_from_the_invoice_is_reversed_and_never_pays_it(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->post($return, $this->postBack($payment, ['Amount' => '240,000']));

        $this->sentWith(self::REVERSE, 'ReversalRequest', ['LoginAccount' => self::PIN, 'Token' => '1001']);
        $this->assertSame('amount_mismatch', $payment->fresh()->failure_code);

        [$second, $return] = $this->start($invoice);
        $this->status['ReversalRequest'] = '-1';
        $this->post($return, $this->postBack($second, ['Amount' => '260000']));
        $this->assertSame('amount_mismatch_not_reversed', $second->fresh()->failure_code);
        $this->assertNotNull($second->fresh()->requires_refund_at);
        $this->assertTrue($second->fresh()->isRefundable());
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_lost_confirm_is_repeated_by_reconciliation_and_already_confirmed_counts_as_paid(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);
        [$never] = $this->start($this->invoice());

        $this->bankStatus = 500;
        $this->post($return, $this->postBack($payment))->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $this->bankStatus = 200;
        $this->status['ConfirmPayment'] = '-1533';
        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(['SalePaymentRequest', 'SalePaymentRequest', 'ConfirmPayment', 'ConfirmPayment'], $this->operations());
        $this->assertSame(PaymentStatus::RequiresAction, $never->fresh()->status);
    }

    public function test_a_refused_sale_request_fails_and_only_rials_are_collected(): void
    {
        $this->gateway();
        $this->status['SalePaymentRequest'] = '-112';

        $this->postJson('/v1/payments', ['invoice' => $this->invoice()->id], $this->apiHeaders())->assertOk()->assertJsonPath('failure_code', 'parsian_112');

        $usd = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $this->postJson('/v1/payments', ['invoice' => $usd->id], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_test_and_live_connections_use_different_bank_hosts(): void
    {
        $test = $this->gateway();
        $live = $this->inMode(true, fn () => $this->gateway(['name' => 'Parsian live']));
        $liveInvoice = $this->inMode(true, fn () => $this->invoice());
        Http::fake([self::LIVE.self::SALE => self::soapResponse('SalePaymentRequest', '<SalePaymentRequestResult><Status>0</Status><Token>5005</Token></SalePaymentRequestResult>')]);

        $this->postJson('/v1/payments', ['invoice' => $liveInvoice->id], $this->apiHeaders(true))->assertOk()
            ->assertJsonPath('payment_gateway', $live->id)->assertJsonPath('redirect_url', self::LIVE.'/NewIPG/?Token=5005');
        Http::assertSentCount(1);

        [$payment] = $this->start($this->invoice());
        $this->assertSame($test->id, $payment->payment_gateway_id);
    }

    public function test_credentials_never_reach_api_output_events_or_logs(): void
    {
        Log::spy();
        $gateway = $this->gateway();
        [$payment, $return] = $this->start($this->invoice());
        $this->post($return, $this->postBack($payment));

        $output = $this->getJson('/v1/payment_gateways', $this->apiHeaders())->assertOk()->getContent()
            .$this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->getContent()
            .$this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->getContent()
            .Event::query()->get()->toJson().Payment::query()->get()->toJson();

        $this->assertStringNotContainsString(self::PIN, $output);
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_definition_is_translated_and_declares_what_parsian_can_do(): void
    {
        $this->assertSame(['redirect', 'return_verify'], array_map(fn ($c) => $c->value, ParsianDriver::definition()->capabilities));
        $this->assertTrue(ParsianDriver::definition()->field('pin')->secret);

        app()->setLocale('fa');
        $this->assertSame('پارسیان (تجارت الکترونیک پارسیان)', ParsianDriver::definition()->label);
    }
}
