<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\Drivers\PasargadDriver;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PasargadDriverTest extends TestCase
{
    private const TEST = 'https://sandbox.pep.shaparak.ir/dorsa1';

    private const LIVE = 'https://pep.shaparak.ir/dorsa1';

    private const CREDENTIALS = ['terminal_number' => '31045678', 'username' => 'pep-user-x', 'password' => 'pep-secret-pw'];

    private const BEARER = 'pep-bearer-token';

    private const AMOUNT = 250000;

    private array $auth = ['resultCode' => 0, 'resultMsg' => 'ok', 'token' => self::BEARER];

    private array $confirm = [];

    private array $inquiry = ['resultCode' => 0, 'data' => ['status' => 0, 'amount' => self::AMOUNT]];

    private array $reverse = ['resultCode' => 0, 'resultMsg' => 'ok'];

    private int $urls = 0;

    private int $bankStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.sandbox.real_gateways' => ['pasargad']]); // a bank-issued test terminal, not the simulator

        $this->travelTo('2026-11-07 10:00:00');
        Http::fake([
            self::TEST.'/token/getToken' => fn () => Http::response($this->auth),
            self::TEST.'/api/payment/purchase' => fn () => Http::response(['resultCode' => 0, 'resultMsg' => 'ok', 'data' => ['urlId' => 'URL'.++$this->urls, 'url' => 'https://sandbox.pep.shaparak.ir/dorsa1/URL'.$this->urls]]),
            self::TEST.'/api/payment/confirm-transactions' => fn () => Http::response($this->confirm, $this->bankStatus),
            self::TEST.'/api/payment/payment-inquiry' => fn () => Http::response($this->inquiry),
            self::TEST.'/api/payment/reverse-transactions' => fn () => Http::response($this->reverse),
        ]);
        $this->confirm = $this->confirmed();
    }

    private function confirmed(int $amount = self::AMOUNT): array
    {
        return ['resultCode' => 0, 'resultMsg' => 'ok', 'data' => ['invoice' => 'x', 'referenceNumber' => '400012345678', 'trackId' => '991122', 'maskedCardNumber' => '502229******5995', 'amount' => $amount]];
    }

    private function gateway(array $attributes = []): PaymentGateway
    {
        return PaymentGateway::create($attributes + ['driver' => 'pasargad', 'name' => 'Pasargad', 'credentials' => self::CREDENTIALS, 'active' => true]);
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

    private function back(Payment $payment, string $return, string $status = 'success', ?string $invoiceId = null)
    {
        return $this->get("{$return}?invoiceId=".($invoiceId ?? $payment->provider_details['order_id'])."&status={$status}&referenceNumber=400012345678&trackId=991122");
    }

    /** @return list<string> paths called, in order */
    private function paths(): array
    {
        return Http::recorded()->map(fn ($pair) => substr($pair[0]->url(), strlen(self::TEST)))->values()->all();
    }

    private function sent(string $path, array $body): void
    {
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST.$path && $r->data() === $body && $r->header('Authorization')[0] === 'Bearer '.self::BEARER);
    }

    public function test_a_token_and_purchase_open_the_payment_and_the_customer_goes_to_the_bank_url(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST.'/token/getToken' && $r->data() === ['username' => 'pep-user-x', 'password' => 'pep-secret-pw']);
        $this->sent('/api/payment/purchase', [
            'invoice' => $payment->provider_details['order_id'], 'invoiceDate' => '2026/11/07 13:30:00', 'amount' => self::AMOUNT,
            'callbackApi' => url($return), 'description' => "Invoice {$invoice->number}", 'payerMail' => 'jenny@example.com',
            'serviceCode' => 8, 'serviceType' => 'PURCHASE', 'terminalNumber' => 31045678,
        ]);
        $this->assertSame('URL1', $payment->provider_reference);
        $this->assertSame(self::TEST.'/URL1', $payment->redirect_url);
    }

    public function test_a_confirmed_return_pays_the_invoice_once_and_a_replay_calls_nothing(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->back($payment, $return)->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=succeeded");
        $this->back($payment, $return)->assertRedirect();

        $this->sent('/api/payment/confirm-transactions', ['invoice' => $payment->provider_details['order_id'], 'urlId' => 'URL1']);
        $this->assertSame(['/token/getToken', '/api/payment/purchase', '/token/getToken', '/api/payment/confirm-transactions'], $this->paths());
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame('400012345678', $payment->fresh()->provider_details['reference_number']);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
    }

    public function test_an_unconfirmed_return_is_a_cancel_after_a_failed_status_and_a_failure_after_success(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        $this->confirm = ['resultCode' => 13045, 'resultMsg' => 'canceled by cardholder'];

        [$canceled, $return] = $this->start($invoice);
        $this->back($canceled, $return, 'failed')->assertRedirect("https://shop.test/done?payment={$canceled->id}&payment_status=canceled");
        $this->assertSame(0, $invoice->fresh()->attempt_count);

        [$forged, $return] = $this->start($invoice);
        $this->back($forged, $return)->assertRedirect("https://shop.test/done?payment={$forged->id}&payment_status=failed");
        $this->assertSame('verification_failed', $forged->fresh()->failure_code);
        $this->assertSame(1, $invoice->fresh()->attempt_count);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_return_naming_another_invoice_is_ignored(): void
    {
        $this->gateway();
        [$payment, $return] = $this->start($this->invoice());

        $this->back($payment, $return, 'success', '12345');

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'confirm-transactions'));
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
    }

    public function test_a_confirmed_amount_that_differs_from_the_invoice_is_reversed_and_never_pays_it(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);
        $this->confirm = $this->confirmed(self::AMOUNT - 10000);

        $this->back($payment, $return);

        $this->sent('/api/payment/reverse-transactions', ['invoice' => $payment->provider_details['order_id'], 'urlId' => 'URL1']);
        $this->assertSame('amount_mismatch', $payment->fresh()->failure_code);

        [$second, $return] = $this->start($invoice);
        $this->reverse = ['resultCode' => 13100, 'resultMsg' => 'refused'];
        $this->back($second, $return);
        $this->assertSame('amount_mismatch_not_reversed', $second->fresh()->failure_code);
        $this->assertNotNull($second->fresh()->requires_refund_at);
        $this->assertTrue($second->fresh()->isRefundable());
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_reconciliation_confirms_only_an_invoice_the_inquiry_reports_paid_and_already_confirmed_uses_the_inquiry_amount(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->bankStatus = 503;
        $this->back($payment, $return)->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $this->bankStatus = 200;
        $this->inquiry = ['resultCode' => 0, 'data' => ['status' => 13031, 'amount' => self::AMOUNT]];
        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $this->inquiry = ['resultCode' => 0, 'data' => ['status' => 0, 'amount' => self::AMOUNT]];
        $this->confirm = ['resultCode' => 13029, 'resultMsg' => 'already confirmed'];
        $this->travel(10)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        $this->sent('/api/payment/payment-inquiry', ['invoiceId' => $payment->provider_details['order_id']]);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(2, collect($this->paths())->filter(fn ($p) => $p === '/api/payment/confirm-transactions')->count());
    }

    public function test_refused_credentials_or_a_refused_purchase_fail_the_start_and_only_rials_are_collected(): void
    {
        $this->gateway();
        $this->auth = ['resultCode' => 13016, 'resultMsg' => 'bad credentials'];

        $this->postJson('/v1/payments', ['invoice' => $this->invoice()->id], $this->apiHeaders())->assertOk()->assertJsonPath('failure_code', 'provider_error');

        $usd = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $this->postJson('/v1/payments', ['invoice' => $usd->id], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_test_and_live_connections_use_different_bank_hosts_and_a_foreign_redirect_is_refused(): void
    {
        $this->gateway();
        $this->inMode(true, fn () => $this->gateway(['name' => 'Pasargad live']));
        $liveInvoice = $this->inMode(true, fn () => $this->invoice());
        Http::fake([
            self::LIVE.'/token/getToken' => Http::response(['resultCode' => 0, 'token' => 'live-bearer']),
            self::LIVE.'/api/payment/purchase' => Http::sequence()
                ->push(['resultCode' => 0, 'data' => ['urlId' => 'LIVE1', 'url' => 'https://pep.shaparak.ir/dorsa1/LIVE1']])
                ->push(['resultCode' => 0, 'data' => ['urlId' => 'LIVE2', 'url' => 'https://evil.example/pay']]),
        ]);

        $this->postJson('/v1/payments', ['invoice' => $liveInvoice->id], $this->apiHeaders(true))->assertOk()->assertJsonPath('redirect_url', self::LIVE.'/LIVE1');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::LIVE.'/api/payment/purchase' && $r->header('Authorization')[0] === 'Bearer live-bearer');
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::TEST));

        $other = $this->inMode(true, fn () => $this->invoice());
        $this->postJson('/v1/payments', ['invoice' => $other->id], $this->apiHeaders(true))->assertOk()->assertJsonPath('failure_code', 'gateway_error');
    }

    public function test_credentials_never_reach_api_output_events_or_logs(): void
    {
        Log::spy();
        $gateway = $this->gateway();
        [$payment, $return] = $this->start($this->invoice());
        $this->back($payment, $return);

        $output = $this->getJson('/v1/payment_gateways', $this->apiHeaders())->assertOk()->getContent()
            .$this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->getContent()
            .$this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->getContent()
            .Event::query()->get()->toJson().Payment::query()->get()->toJson();

        foreach ([...array_values(self::CREDENTIALS), self::BEARER] as $value) {
            $this->assertStringNotContainsString($value, $output);
        }
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_definition_is_translated_and_declares_what_pasargad_can_do(): void
    {
        $this->assertSame(['redirect', 'return_verify'], array_map(fn ($c) => $c->value, PasargadDriver::definition()->capabilities));
        $this->assertSame(['terminal_number', 'username', 'password'], array_map(fn ($f) => $f->name, PasargadDriver::definition()->credentials));

        app()->setLocale('fa');
        $this->assertSame('پاسارگاد (پرداخت الکترونیک پاسارگاد)', PasargadDriver::definition()->label);
    }
}
