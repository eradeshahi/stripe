<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\Gateways\Drivers\ZarinpalDriver;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZarinpalDriverTest extends TestCase
{
    private const MERCHANT = '11111111-2222-3333-4444-555555555555';

    private const AUTHORITY = 'A00000000000000000000000000000012345';

    private const SANDBOX = 'https://sandbox.zarinpal.com';

    private const LIVE = 'https://payment.zarinpal.com';

    private const REQUEST = self::SANDBOX.'/pg/v4/payment/request.json';

    private const VERIFY = self::SANDBOX.'/pg/v4/payment/verify.json';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers.zarinpal' => ZarinpalDriver::class]);
    }

    private const ACCESS_TOKEN = 'zp-access-token-secret-123';

    private const GRAPHQL = 'https://sandbox.zarinpal.com/api/v4/graphql/';

    private function gateway(array $credentials = []): PaymentGateway
    {
        return PaymentGateway::create(['driver' => 'zarinpal', 'name' => 'Zarinpal', 'credentials' => $credentials + ['merchant_id' => self::MERCHANT], 'active' => true]);
    }

    /** A paid irt invoice whose verify reported ref_id 201. */
    private function paid(): Payment
    {
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->verified()]);
        [$payment, $return] = $this->start($this->invoice());
        $this->back($return);

        return $payment->fresh();
    }

    private function invoice(string $currency = 'irt', int $amount = 50000): Invoice
    {
        $price = $this->makePrice(['currency' => $currency, 'unit_amount' => $amount]);

        return Invoice::query()->where('subscription_id', $this->makeSubscription(items: $price)->id)->firstOrFail();
    }

    private function accepted(string $authority = self::AUTHORITY): PromiseInterface
    {
        return Http::response(['data' => ['code' => 100, 'message' => 'Success', 'authority' => $authority, 'fee_type' => 'Merchant', 'fee' => 500], 'errors' => []]);
    }

    private function verified(int $code = 100): PromiseInterface
    {
        return Http::response(['data' => ['code' => $code, 'message' => 'Verified', 'card_pan' => '502229******5995', 'ref_id' => 201, 'fee' => 500], 'errors' => []]);
    }

    private function rejected(int $code, string $message = 'Failed', int $status = 200): PromiseInterface
    {
        return Http::response(['data' => [], 'errors' => ['code' => $code, 'message' => $message, 'validations' => []]], $status);
    }

    /** @return array{0: Payment, 1: string} */
    private function start(Invoice $invoice): array
    {
        $id = $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'return_url' => 'https://shop.test/done'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'requires_action')->json('id');
        $payment = Payment::query()->findOrFail($id);

        return [$payment, "/pay/return/{$payment->return_token}"];
    }

    private function back(string $return, string $status = 'OK', string $authority = self::AUTHORITY)
    {
        return $this->get("{$return}?Authority={$authority}&Status={$status}");
    }

    public function test_the_payment_request_goes_to_the_sandbox_in_the_matching_currency_and_redirects_to_startpay(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted()]);

        $payment = $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())
            ->assertOk()->assertJsonPath('provider', 'zarinpal')->assertJsonPath('payment_gateway', $gateway->id)
            ->assertJsonPath('provider_reference', self::AUTHORITY)->assertJsonPath('redirect_url', self::SANDBOX.'/pg/StartPay/'.self::AUTHORITY)
            ->assertJsonMissingPath('return_token')->json();

        $token = Payment::query()->findOrFail($payment['id'])->return_token;
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::REQUEST
            && $r['merchant_id'] === self::MERCHANT && $r['amount'] === 50000 && $r['currency'] === 'IRT'
            && $r['callback_url'] === url("/pay/return/{$token}") && $r['metadata']['order_id'] === $invoice->number
            && $r['metadata']['email'] === 'jenny@example.com' && ! isset($r['metadata']['mobile']));
    }

    public function test_irr_amounts_and_mobile_numbers_are_normalized_and_a_live_connection_uses_the_production_host(): void
    {
        $this->gateway();
        $invoice = $this->invoice('irr', 120000);
        $invoice->forceFill(['customer_phone' => '+98 912 345 6789'])->save();
        Http::fake(['*' => Http::sequence()->push(['data' => ['code' => 100, 'authority' => self::AUTHORITY]])->push(['data' => ['code' => 100, 'authority' => 'A0000000000000000000000000000000LIVE']])]);

        $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r['currency'] === 'IRR' && $r['amount'] === 120000 && $r['metadata']['mobile'] === '09123456789');

        // A live connection exists only in live mode and talks to the production host.
        $live = $this->inMode(true, fn () => PaymentGateway::create(['driver' => 'zarinpal', 'name' => 'Live', 'credentials' => ['merchant_id' => 'live-merchant-id'], 'active' => true]));
        $liveInvoice = $this->inMode(true, fn () => Invoice::query()->where('subscription_id', $this->makeSubscription(items: $this->makePrice(['currency' => 'irt', 'unit_amount' => 9000]))->id)->firstOrFail());

        $this->postJson('/v1/payments', ['invoice' => $liveInvoice->id], $this->apiHeaders(true))
            ->assertOk()->assertJsonPath('payment_gateway', $live->id)->assertJsonPath('redirect_url', self::LIVE.'/pg/StartPay/A0000000000000000000000000000000LIVE');
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::LIVE) && $r['merchant_id'] === 'live-merchant-id');
        $this->inMode(false, fn () => $this->assertSame(1, Payment::query()->count()));
    }

    public function test_currencies_and_minimum_amounts_are_enforced_before_any_call(): void
    {
        $this->gateway();
        Http::fake();

        $this->postJson('/v1/payments', ['invoice' => $this->invoice('usd', 1000)->id], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'payment_gateway_unavailable');
        $this->postJson('/v1/payments', ['invoice' => $this->invoice('irt', 500)->id], $this->apiHeaders())->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_a_browser_claiming_success_settles_nothing_until_the_gateway_verifies_and_a_repeat_settles_once(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => Http::sequence()
            ->push(['data' => [], 'errors' => ['code' => -51, 'message' => 'Payment failed']])
            ->push(['data' => ['code' => 100, 'ref_id' => 201]])
            ->push(['data' => ['code' => 101, 'ref_id' => 201]])]);
        [$payment, $return] = $this->start($invoice);

        $this->back($return)->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=failed");
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame('payment_failed', $payment->fresh()->failure_code);
    }

    public function test_a_verified_return_pays_the_invoice_once(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->verified(100)]);
        [$payment, $return] = $this->start($invoice);

        $this->back($return)->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=succeeded");
        $this->back($return)->assertRedirect();

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::VERIFY && $r->data() === ['merchant_id' => self::MERCHANT, 'amount' => 50000, 'authority' => self::AUTHORITY]);
        Http::assertSentCount(2);
    }

    public function test_code_101_already_verified_counts_as_success(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->verified(101)]);
        [, $return] = $this->start($invoice);

        $this->back($return)->assertRedirect();
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_a_cancelled_return_is_canceled_and_a_foreign_authority_is_refused_without_a_verify_call(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->rejected(-54, 'Invalid authority')]);
        [$payment, $return] = $this->start($invoice);

        $this->back($return, 'OK', 'A00000000000000000000000000000099999')->assertRedirect();
        Http::assertSentCount(1);
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $this->back($return, 'NOK')->assertRedirect("https://shop.test/done?payment={$payment->id}&payment_status=canceled");
        $this->assertSame(PaymentStatus::Canceled, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_forged_nok_does_not_hide_a_payment_the_gateway_verifies(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->verified()]);
        [, $return] = $this->start($invoice);

        $this->back($return, 'NOK')->assertRedirect();
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_an_amount_the_gateway_does_not_confirm_blocks_the_payment(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->rejected(-50, 'Amount mismatch')]);
        [$payment, $return] = $this->start($invoice);

        $this->back($return)->assertRedirect();
        $this->assertSame('amount_mismatch', $payment->fresh()->failure_code);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_gateway_refusal_or_outage_fails_the_start_and_unmapped_codes_are_kept(): void
    {
        $this->gateway();
        Http::fake([self::REQUEST => Http::sequence()
            ->push(['data' => [], 'errors' => ['code' => -9, 'message' => 'Validation error', 'validations' => []]], 422)
            ->push(['data' => [], 'errors' => ['code' => -99, 'message' => 'x']])
            ->push('down', 503)]);

        foreach (['invalid_request', 'zarinpal_99', 'provider_error'] as $code) {
            $this->postJson('/v1/payments', ['invoice' => $this->invoice()->id], $this->apiHeaders());
            $this->assertSame($code, Payment::query()->latest('created_at')->latest('id')->firstOrFail()->failure_code);
        }
    }

    public function test_credentials_never_appear_in_api_output_events_or_payment_rows(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->invoice();
        Http::fake([self::REQUEST => $this->accepted(), self::VERIFY => $this->verified()]);
        [$payment, $return] = $this->start($invoice);
        $this->back($return);

        $outputs = [
            $this->getJson('/v1/payment_gateways', $this->apiHeaders())->assertOk()->getContent(),
            $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->getContent(),
            $this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->getContent(),
            Event::query()->get()->toJson(),
            Payment::query()->get()->makeVisible('return_token')->toJson(),
        ];

        foreach ($outputs as $output) {
            $this->assertStringNotContainsString(self::MERCHANT, $output);
        }
        $this->assertStringContainsString('5555', $outputs[0]);
    }

    public function test_reconciliation_verifies_only_an_authority_the_inquiry_reports_paid(): void
    {
        $this->gateway();
        $invoice = $this->invoice();
        $inquiry = fn (string $status) => Http::response(['data' => ['status' => $status, 'code' => 100], 'errors' => []]);
        Http::fake([
            self::REQUEST => $this->accepted(),
            self::SANDBOX.'/pg/v4/payment/inquiry.json' => Http::sequence()->pushResponse($inquiry('IN_BANK'))->pushResponse($inquiry('PAID')),
            self::VERIFY => $this->verified(100),
        ]);
        [$payment] = $this->start($invoice);

        $this->travel(6)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->attempt_count);
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === self::VERIFY);

        $this->travel(10)->minutes();
        $this->artisan('billing:payments:reconcile')->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/pg/v4/payment/inquiry.json' && $r->data() === ['merchant_id' => self::MERCHANT, 'authority' => self::AUTHORITY]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::VERIFY && $r->data() === ['merchant_id' => self::MERCHANT, 'amount' => 50000, 'authority' => self::AUTHORITY]);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
    }

    public function test_the_label_follows_the_interface_language(): void
    {
        $this->getJson('/v1/payment_gateways/drivers', $this->apiHeaders())->assertOk()->assertJsonFragment(['id' => 'zarinpal', 'label' => 'Zarinpal']);
        $this->assertSame('Merchant ID', ZarinpalDriver::definition()->field('merchant_id')->label);

        app()->setLocale('fa');
        $this->assertSame('زرین‌پال', ZarinpalDriver::definition()->label);
        $this->assertSame('مرچنت کد (Merchant ID)', ZarinpalDriver::definition()->field('merchant_id')->label);
    }

    public function test_the_definition_declares_what_zarinpal_can_do(): void
    {
        $definition = ZarinpalDriver::definition();

        $this->assertSame(['redirect', 'return_verify', 'refunds'], array_map(fn ($c) => $c->value, $definition->capabilities));
        $this->assertFalse($definition->field('access_token')->required);
        $this->assertSame(1000, $definition->minimum('irt'));
        $this->assertTrue($definition->field('merchant_id')->secret);
    }

    public function test_without_an_access_token_refunds_stay_record_only(): void
    {
        $this->gateway();
        $payment = $this->paid();
        $this->assertSame('201', $payment->provider_details['ref_id']);

        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 10000], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'reference');
        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 10000, 'reference' => 'zp-panel-1'], $this->apiHeaders())->assertOk()->assertJsonPath('issued_via', 'recorded');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'graphql'));
    }

    public function test_with_an_access_token_a_refund_is_issued_through_the_graphql_api_in_rials(): void
    {
        $gateway = $this->gateway(['access_token' => self::ACCESS_TOKEN]);
        $payment = $this->paid();
        Http::fake([self::GRAPHQL => Http::sequence()
            ->push(['data' => ['resource' => ['terminal_id' => '1', 'id' => '9001', 'amount' => 200000, 'timeline' => ['refund_amount' => 200000, 'refund_time' => '2026-11-07', 'refund_status' => 'PENDING']]]])
            ->push(['data' => ['resource' => null], 'errors' => [['message' => 'Session is not refundable']]])
            ->push(['message' => 'Unauthenticated.'], 401)]);

        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 20000, 'reason' => 'duplicate'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('reference', '9001')->assertJsonPath('issued_via', 'gateway');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::GRAPHQL && $r->header('Authorization')[0] === 'Bearer '.self::ACCESS_TOKEN
            && str_contains($r['query'], 'AddRefund(session_id: $session_id')
            && $r['variables'] === ['session_id' => '201', 'amount' => 200000, 'description' => "Refund of {$payment->id}", 'method' => 'PAYA', 'reason' => 'DUPLICATE_TRANSACTION']);

        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 5000], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed')->assertJsonPath('error.message', 'Session is not refundable');
        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 5000], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed');
        $this->postJson("/v1/payments/{$payment->id}/refunds", ['amount' => 1000], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'gateway_refund_failed');
        $this->assertCount(3, Http::recorded(fn (HttpRequest $r) => $r->url() === self::GRAPHQL));

        $output = $this->getJson("/v1/payment_gateways/{$gateway->id}", $this->apiHeaders())->getContent().Event::query()->get()->toJson()
            .$this->getJson("/v1/payments/{$payment->id}/refunds", $this->apiHeaders())->getContent();
        $this->assertStringNotContainsString(self::ACCESS_TOKEN, $output);
    }
}
