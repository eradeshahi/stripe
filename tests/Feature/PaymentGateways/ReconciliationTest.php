<?php

namespace Tests\Feature\PaymentGateways;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Services\InvoiceService;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\Gateways\AcmeDriver;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    private const SANDBOX = 'https://sandbox.acme-pay.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.drivers' => ['acme' => AcmeDriver::class]]);
    }

    private function gateway(): PaymentGateway
    {
        return PaymentGateway::create([
            'driver' => 'acme', 'name' => 'Acme', 'active' => true,
            'credentials' => ['merchant_id' => 'm_1', 'api_key' => 'acme_secret_key_9876', 'webhook_secret' => 'whsec_acme'],
        ]);
    }

    private function openInvoice(): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
    }

    private function start(Invoice $invoice): string
    {
        return $this->postJson('/v1/payments', ['invoice' => $invoice->id], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'requires_action')->json('id');
    }

    private function paid(string $id, string $amount = '10.00'): array
    {
        return ['id' => $id, 'status' => 'paid', 'amount' => $amount, 'currency' => 'USD'];
    }

    private function platformPayment(Invoice $invoice): Payment
    {
        return Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake', 'provider_reference' => 'prov_1',
            'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::RequiresAction,
        ]);
    }

    private function reconcile(): void
    {
        $this->artisan('billing:payments:reconcile')->assertSuccessful();
    }

    public function test_a_payment_whose_return_never_settled_is_looked_up_with_backoff_and_settled_once(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::response(['id' => 'acme_1', 'url' => self::SANDBOX.'/pay/acme_1']),
            self::SANDBOX.'/v1/payments/acme_1' => Http::sequence()->push(['id' => 'acme_1', 'status' => 'open'])->push($this->paid('acme_1')),
        ]);
        $id = $this->start($invoice);

        // Too young: the customer may still be at the gateway.
        $this->reconcile();
        Http::assertSentCount(1);

        $this->travel(6)->minutes();
        $this->reconcile();
        $this->reconcile();
        $this->assertSame(PaymentStatus::RequiresAction, Payment::query()->findOrFail($id)->status);
        Http::assertSentCount(2);

        $this->travel(10)->minutes();
        $this->artisan('billing:payments:reconcile')->expectsOutput('Checked 1 payment(s): 1 settled, 0 abandoned, 0 error(s).');
        $this->travel(10)->minutes();
        $this->reconcile();

        Http::assertSentCount(3);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && $r->url() === self::SANDBOX.'/v1/payments/acme_1' && $r->hasHeader('Authorization', 'Bearer acme_secret_key_9876'));
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
    }

    public function test_a_failing_lookup_is_reported_without_stopping_the_run_and_closed_invoices_or_platform_payments_are_not_asked(): void
    {
        Exceptions::fake();
        $this->gateway();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::sequence()
                ->push(['id' => 'acme_down', 'url' => self::SANDBOX.'/a'])->push(['id' => 'acme_ok', 'url' => self::SANDBOX.'/b'])->push(['id' => 'acme_closed', 'url' => self::SANDBOX.'/c']),
            self::SANDBOX.'/v1/payments/acme_down' => Http::response('down', 503),
            self::SANDBOX.'/v1/payments/acme_ok' => Http::response($this->paid('acme_ok')),
            self::SANDBOX.'/v1/payments/acme_closed' => Http::response($this->paid('acme_closed')),
        ]);
        $down = $this->start($this->openInvoice());
        $okInvoice = $this->openInvoice();
        $this->start($okInvoice);
        $closed = $this->openInvoice();
        $this->start($closed);
        app(InvoiceService::class)->markPaid($closed, outOfBand: true);
        $platform = $this->platformPayment($this->openInvoice());

        $this->travel(6)->minutes();
        $this->reconcile();

        Exceptions::assertReported(RequestException::class);
        $this->assertSame(PaymentStatus::RequiresAction, Payment::query()->findOrFail($down)->status);
        $this->assertSame(InvoiceStatus::Paid, $okInvoice->fresh()->status);
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/v1/payments/acme_closed');
        $this->assertSame(PaymentStatus::RequiresAction, $platform->fresh()->status);
    }

    public function test_without_a_connection_nothing_is_called_and_platform_payments_are_never_abandoned(): void
    {
        Http::fake();
        $payment = $this->platformPayment($this->openInvoice());

        $this->travel(49)->hours();
        $this->reconcile();

        Http::assertNothingSent();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
    }

    public function test_payments_unresolved_after_the_cutoff_are_abandoned_and_money_arriving_later_still_pays_the_invoice(): void
    {
        $gateway = $this->gateway();
        $invoice = $this->openInvoice();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::response(['id' => 'acme_late', 'url' => self::SANDBOX.'/pay']),
            self::SANDBOX.'/v1/payments/acme_late' => Http::response(['id' => 'acme_late', 'status' => 'open']),
        ]);
        $id = $this->start($invoice);
        $other = $this->openInvoice();
        $charge = Payment::create([
            'invoice_id' => $other->id, 'customer_id' => $other->customer_id, 'provider' => 'acme', 'payment_gateway_id' => $gateway->id,
            'provider_reference' => 'acme_charge', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Pending,
        ]);

        $this->travel(49)->hours();
        $this->artisan('billing:payments:reconcile')->expectsOutput('Checked 0 payment(s): 0 settled, 1 abandoned, 0 error(s).');

        $payment = Payment::query()->findOrFail($id);
        $this->assertSame(PaymentStatus::Canceled, $payment->status);
        $this->assertSame('abandoned', $payment->failure_code);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame(0, $invoice->fresh()->attempt_count);
        $this->assertSame(0, Event::query()->where('type', 'payment.failed')->count());
        // An accepted off-session charge keeps the in-flight rule of PaymentService.
        $this->assertSame(PaymentStatus::Pending, $charge->fresh()->status);

        $raw = json_encode(['id' => 'evt_late', 'type' => 'payment.updated', 'payment' => $this->paid('acme_late')]);
        $this->call('POST', "/webhooks/gateways/{$gateway->id}", [], [], [], $this->transformHeadersToServerVars([
            'Acme-Signature' => hash_hmac('sha256', $raw, 'whsec_acme'), 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $raw)->assertOk();

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_an_amount_mismatch_found_by_a_lookup_is_kept_flagged_for_a_refund_and_shown_in_the_dashboard(): void
    {
        $this->gateway();
        $invoice = $this->openInvoice();
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::response(['id' => 'acme_m', 'url' => self::SANDBOX.'/pay']),
            self::SANDBOX.'/v1/payments/acme_m' => Http::response($this->paid('acme_m', '9.99')),
        ]);
        $id = $this->start($invoice);

        $this->travel(6)->minutes();
        $this->reconcile();

        $payment = Payment::query()->findOrFail($id);
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertSame('amount_mismatch', $payment->failure_code);
        $this->assertEquals(['reported_amount' => 999, 'reported_currency' => 'usd'], $payment->provider_details);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame(1, Event::query()->where('object_id', $id)->where('type', 'payment.failed')->count());
        $this->assertSame(1, Event::query()->where('object_id', $id)->where('type', 'payment.requires_refund')->count());
        $this->assertSame(0, $invoice->fresh()->attempt_count);

        $this->actingAs(User::create(['name' => 'Tester', 'email' => 'admin@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin]));
        $this->get('/dashboard/payments')->assertOk()->assertSee('Refund required');
        $this->get("/dashboard/payments/{$id}")->assertOk()->assertSee('9.99 USD')->assertSee('it was not refunded')->assertSee('Amount reported by the gateway');
    }

    public function test_a_lookup_settling_money_the_merchant_reported_meanwhile_under_its_reference_is_not_flagged(): void
    {
        $this->gateway();
        $same = $this->openInvoice();
        $other = $this->openInvoice();
        // The merchant reports a payment while the lookup is in flight: once with the gateway's reference, once with its own.
        $reportedDuringLookup = fn (Invoice $invoice, string $reference, string $id) => function () use ($invoice, $reference, $id) {
            app(InvoiceService::class)->recordPayment($invoice->fresh(), ['reference' => $reference]);

            return Http::response($this->paid($id));
        };
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::sequence()->push(['id' => 'acme_s', 'url' => self::SANDBOX.'/s'])->push(['id' => 'acme_o', 'url' => self::SANDBOX.'/o']),
            self::SANDBOX.'/v1/payments/acme_s' => $reportedDuringLookup($same, 'acme_s', 'acme_s'),
            self::SANDBOX.'/v1/payments/acme_o' => $reportedDuringLookup($other, 'cash_1', 'acme_o'),
        ]);
        $sameId = $this->start($same);
        $otherId = $this->start($other);

        $this->travel(6)->minutes();
        $this->reconcile();

        $this->assertSame([PaymentStatus::Succeeded, null], [Payment::query()->findOrFail($sameId)->status, Payment::query()->findOrFail($sameId)->requires_refund_at]);
        $this->assertSame(PaymentStatus::Succeeded, Payment::query()->findOrFail($otherId)->status);
        $this->assertNotNull(Payment::query()->findOrFail($otherId)->requires_refund_at);
        $this->assertSame([$otherId], Event::query()->where('type', 'payment.requires_refund')->pluck('object_id')->all());
        $this->assertSame(1, $same->invoicePayments()->count());
    }

    public function test_a_payment_whose_invoice_the_merchant_paid_with_its_reference_is_looked_up_and_settles_as_that_money(): void
    {
        $this->gateway();
        $invoices = ['acme_same' => $this->openInvoice(), 'acme_less' => $this->openInvoice(), 'acme_else' => $this->openInvoice()];
        Http::fake([
            self::SANDBOX.'/v1/payments' => Http::sequence()->push(['id' => 'acme_same', 'url' => self::SANDBOX.'/1'])
                ->push(['id' => 'acme_less', 'url' => self::SANDBOX.'/2'])->push(['id' => 'acme_else', 'url' => self::SANDBOX.'/3']),
            self::SANDBOX.'/v1/payments/acme_same' => Http::response($this->paid('acme_same')),
            self::SANDBOX.'/v1/payments/acme_less' => Http::response($this->paid('acme_less')),
            self::SANDBOX.'/v1/payments/acme_else' => Http::response($this->paid('acme_else')),
        ]);
        $ids = array_map(fn (Invoice $invoice) => $this->start($invoice), $invoices);
        // Reported before any lookup: the whole amount and 600 of it under the gateway's reference, the third under another one.
        app(InvoiceService::class)->recordPayment($invoices['acme_same'], ['reference' => 'acme_same']);
        app(InvoiceService::class)->recordPayment($invoices['acme_less'], ['reference' => 'bank_1', 'amount' => 400]);
        app(InvoiceService::class)->recordPayment($invoices['acme_less']->fresh(), ['reference' => 'acme_less', 'amount' => 600]);
        app(InvoiceService::class)->recordPayment($invoices['acme_else'], ['reference' => 'cash_1']);

        $this->travel(6)->minutes();
        $this->assertSame(['requires_action', 'requires_action', 'canceled'], array_map(fn (string $id) => Payment::query()->findOrFail($id)->status->value, array_values($ids)));
        $this->artisan('billing:payments:reconcile')->expectsOutput('Checked 2 payment(s): 2 settled, 0 abandoned, 0 error(s).');
        $this->travel(49)->hours();
        $this->reconcile();

        $payments = array_map(fn (string $id) => Payment::query()->findOrFail($id), $ids);
        $this->assertSame([PaymentStatus::Succeeded, null], [$payments['acme_same']->status, $payments['acme_same']->requires_refund_at]);
        $this->assertSame([PaymentStatus::Succeeded, 400], [$payments['acme_less']->status, $payments['acme_less']->provider_details['over_collected_amount']]);
        $this->assertNotNull($payments['acme_less']->requires_refund_at);
        // Paid by other money: canceled with the invoice paid and never asked, so nothing is verified or captured for it.
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/v1/payments/acme_else');
        $this->assertSame([PaymentStatus::Canceled, null], [$payments['acme_else']->status, $payments['acme_else']->failure_code]);
        $this->assertSame([1, 2, 1], [$invoices['acme_same']->invoicePayments()->count(), $invoices['acme_less']->invoicePayments()->count(), $invoices['acme_else']->invoicePayments()->count()]);
        $this->assertSame([$ids['acme_less']], Event::query()->where('type', 'payment.requires_refund')->pluck('object_id')->all());
    }
}
