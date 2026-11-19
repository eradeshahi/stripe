<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SepDriverTest extends TestCase
{
    private const TEST = 'https://sandbox.sep.shaparak.ir';

    private const LIVE = 'https://sep.shaparak.ir';

    private const TERMINAL = '98765432';

    private const AMOUNT = 250000;

    private function gateway(array $attributes = []): PaymentGateway
    {
        return PaymentGateway::create($attributes + ['driver' => 'sep', 'name' => 'Saman', 'credentials' => ['terminal_id' => self::TERMINAL], 'active' => true]);
    }

    private function invoice(): Invoice
    {
        $subscription = $this->makeSubscription(items: $this->makePrice(['currency' => 'irr', 'unit_amount' => self::AMOUNT]));

        return Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();
    }

    private int $tokens = 0;

    private ?array $tokenBody = null;

    private array $verifyBody = [];

    private array $reverseBody = ['ResultCode' => 0, 'Success' => true];

    private int $bankStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.sandbox.real_gateways' => ['sep']]); // a bank-issued test terminal, not the simulator

        Http::fake([
            self::TEST.'/onlinepg/onlinepg' => fn () => Http::response($this->tokenBody ?? ['status' => 1, 'token' => 'tok_sep_'.++$this->tokens]),
            self::TEST.'/verifyTxnRandomSessionkey/ipg/VerifyTransaction' => fn () => Http::response($this->verifyBody, $this->bankStatus),
            self::TEST.'/verifyTxnRandomSessionkey/ipg/ReverseTransaction' => fn () => Http::response($this->reverseBody),
        ]);
    }

    /** @return array{0: Payment, 1: string} the started payment and its return path */
    private function start(Invoice $invoice): array
    {
        $id = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'return_url' => 'https://shop.test/done'], $this->apiHeaders())->assertOk()->json('id');
        $payment = Payment::query()->findOrFail($id);

        return [$payment, "/pay/return/{$payment->return_token}"];
    }

    private function fakeVerify(array $verify, array $reverse = ['ResultCode' => 0, 'Success' => true]): void
    {
        $this->verifyBody = $verify;
        $this->reverseBody = $reverse;
    }

    private function verified(int $amount = self::AMOUNT): array
    {
        return ['ResultCode' => 0, 'ResultDescription' => 'ok', 'Success' => true, 'VerifyInfo' => ['RefNum' => 'ref1', 'OrginalAmount' => $amount, 'AffectiveAmount' => $amount]];
    }

    private function postBack(Payment $payment, array $overrides = []): array
    {
        return $overrides + ['State' => 'OK', 'Status' => '2', 'RefNum' => 'ref1', 'ResNum' => $payment->id, 'TraceNo' => '123456', 'Amount' => (string) self::AMOUNT, 'SecurePan' => '621986****8080'];
    }

    public function test_the_customer_is_sent_to_the_bank_with_a_post_form_and_a_forged_post_back_settles_nothing(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST.'/onlinepg/onlinepg' && $r['action'] === 'token' && $r['TerminalId'] === (int) self::TERMINAL
            && $r['Amount'] === self::AMOUNT && $r['ResNum'] === $payment->id && $r['RedirectUrl'] === url($return) && ! isset($r['CellNumber']));
        $this->assertSame(PaymentStatus::RequiresAction, $payment->status);
        $this->assertSame('tok_sep_1', $payment->provider_reference);
        // assertEquals: MySQL JSON columns do not keep key order.
        $this->assertEquals(['method' => 'POST', 'url' => self::TEST.'/OnlinePG/OnlinePG', 'fields' => ['Token' => 'tok_sep_1']], $payment->redirect);
        $this->get($payment->redirect_url)->assertOk()->assertSee('name="Token" value="tok_sep_1"', false);

        $this->fakeVerify(['ResultCode' => -2, 'Success' => false]);
        $this->post($return, $this->postBack($payment))->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=failed");
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_verified_return_pays_the_invoice_once_and_a_replay_does_not_verify_again(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);
        $this->fakeVerify($this->verified());

        $this->post($return, $this->postBack($payment))->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=succeeded");
        $this->post($return, $this->postBack($payment))->assertRedirect();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST.'/verifyTxnRandomSessionkey/ipg/VerifyTransaction' && $r->data() === ['RefNum' => 'ref1', 'TerminalNumber' => (int) self::TERMINAL]);
        Http::assertSentCount(2);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
    }

    public function test_a_declined_or_canceled_return_is_not_verified_and_only_a_decline_counts_as_an_attempt(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$canceled, $return] = $this->start($invoice);
        $this->post($return, ['State' => 'CanceledByUser', 'Status' => '1', 'ResNum' => $canceled->id])->assertRedirect("https://shop.test/done?payment={$canceled->id}&payment_status=canceled");
        $this->assertSame(0, $invoice->fresh()->attempt_count);

        [$declined, $return] = $this->start($invoice);
        $this->post($return, ['State' => 'Failed', 'Status' => '3', 'ResNum' => $declined->id])->assertRedirect("https://shop.test/done?payment={$declined->id}&payment_status=failed");
        $this->assertSame(1, $invoice->fresh()->attempt_count);
        $this->assertSame('declined', $declined->fresh()->failure_code);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'VerifyTransaction'));
    }

    public function test_a_return_naming_another_payment_is_ignored(): void
    {
        $this->gateway();
        [$payment, $return] = $this->start($this->invoice());
        $this->fakeVerify($this->verified());

        $this->post($return, $this->postBack($payment, ['ResNum' => 'pay_other']));

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'VerifyTransaction'));
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
    }

    public function test_an_amount_that_differs_from_the_invoice_is_reversed_and_never_pays_it(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);
        $this->fakeVerify($this->verified(self::AMOUNT - 10000));

        $this->post($return, $this->postBack($payment));

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TEST.'/verifyTxnRandomSessionkey/ipg/ReverseTransaction' && $r['RefNum'] === 'ref1');
        $this->assertSame('amount_mismatch', $payment->fresh()->failure_code);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);

        [$second, $return] = $this->start($invoice);
        $this->fakeVerify($this->verified(self::AMOUNT + 1), ['ResultCode' => -1, 'Success' => false]);
        $this->post($return, $this->postBack($second));
        $this->assertSame('amount_mismatch_not_reversed', $second->fresh()->failure_code);
        $this->assertNotNull($second->fresh()->requires_refund_at);
        $this->assertTrue($second->fresh()->isRefundable());
    }

    public function test_an_unreachable_bank_or_an_already_verified_transaction_leaves_the_payment_open(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);

        $this->bankStatus = 503;
        $this->post($return, $this->postBack($payment))->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $this->bankStatus = 200;
        $this->fakeVerify(['ResultCode' => 2, 'Success' => false]);
        $this->post($return, $this->postBack($payment))->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_the_ref_num_is_kept_at_the_post_back_and_reconciliation_repeats_the_verify_that_timed_out(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        [$payment, $return] = $this->start($invoice);
        [$never] = $this->start($this->invoice());

        $this->bankStatus = 503;
        $this->post($return, $this->postBack($payment, ['Rrn' => '9988776655']))->assertRedirect();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        $this->assertEquals(['ref_num' => 'ref1', 'trace_no' => '123456', 'rrn' => '9988776655'], $payment->fresh()->provider_details);

        $this->bankStatus = 200;
        $this->fakeVerify(['ResultCode' => 2, 'Success' => false]);
        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $verified = $this->verified();
        $verified['VerifyInfo'] += ['StraceNo' => '654321', 'RRN' => '9988776655'];
        $this->fakeVerify($verified);
        $this->travel(10)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertEquals(['ref_num' => 'ref1', 'trace_no' => '654321', 'rrn' => '9988776655'], $payment->fresh()->provider_details);
        $this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->assertJsonPath('provider_details.trace_no', '654321');
        // Three verify calls (return, code 2, success) and none for the payment the bank never posted back.
        Http::assertSentCount(5);
        $this->assertSame(PaymentStatus::RequiresAction, $never->fresh()->status);
    }

    public function test_a_refused_token_fails_the_payment_and_only_rials_are_collected(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        $this->tokenBody = ['status' => -1, 'errorCode' => '5', 'errorDesc' => 'terminal'];

        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('failure_code', 'gateway_error');

        $usd = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $this->postJson('/v1/payments', ['invoice' => $usd->id], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
    }

    public function test_test_and_live_connections_use_different_bank_hosts(): void
    {
        $test = $this->gateway();
        $live = $this->inMode(true, fn () => $this->gateway(['name' => 'Saman live']));
        $liveInvoice = $this->inMode(true, fn () => $this->invoice());
        Http::fake([self::LIVE.'/onlinepg/onlinepg' => Http::response(['status' => 1, 'token' => 'tok_live'])]);

        $this->postJson('/v1/payments', ['invoice' => $liveInvoice->id], $this->apiHeaders(true))->assertOk()->assertJsonPath('payment_gateway', $live->id);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::LIVE.'/onlinepg/onlinepg');
        Http::assertSentCount(1);

        [$payment] = $this->start($this->invoice());
        $this->assertSame($test->id, $payment->payment_gateway_id);
    }

    public function test_credentials_never_reach_api_output_events_or_logs(): void
    {
        Log::spy();
        $gateway = $this->gateway();
        [$payment, $return] = $this->start($this->invoice());
        $this->fakeVerify($this->verified());
        $this->post($return, $this->postBack($payment));

        $output = $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->assertOk()->getContent()
            .$this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->assertOk()->assertJsonMissingPath('return_token')->getContent();

        $this->assertStringNotContainsString(self::TERMINAL, $output.Event::query()->get()->toJson());
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_without_a_connection_nothing_calls_the_bank(): void
    {
        Http::fake();

        // Test mode falls back to the sandbox simulator, which never contacts a bank.
        $this->postJson('/v1/payments', ['invoice' => $this->invoice()->id], $this->apiHeaders())->assertOk()->assertJsonPath('provider', 'sandbox');
        Http::assertNothingSent();
    }
}
