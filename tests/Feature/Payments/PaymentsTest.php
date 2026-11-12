<?php

namespace Tests\Feature\Payments;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\CallbackGuard;
use App\Billing\Payments\PaymentManager;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\PaymentService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ProviderCallback;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    private const SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'billing.payments.providers.fake.webhook_secret' => self::SECRET,
            'billing.payments.providers.external.endpoint' => 'https://gateway.test',
            'billing.payments.providers.external.webhook_secret' => 'ext_secret',
        ]);
    }

    private function openInvoice(): Invoice
    {
        $subscription = $this->makeSubscription();

        return Invoice::query()->where('subscription_id', $subscription->id)->firstOrFail();
    }

    private function startPayment(?Invoice $invoice = null, string $provider = 'fake'): array
    {
        $invoice ??= $this->openInvoice();

        return $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => $provider], $this->apiHeaders())
            ->assertOk()->json();
    }

    private function sendCallback(array $body, array $overrides = [], string $provider = 'fake', string $secret = self::SECRET)
    {
        $raw = json_encode($body);
        $timestamp = $overrides['timestamp'] ?? now()->getTimestamp();
        $headers = [
            'X-Timestamp' => (string) $timestamp,
            'X-Signature' => $overrides['signature'] ?? CallbackGuard::sign($raw, $secret, $timestamp),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        return $this->call('POST', "/webhooks/payments/{$provider}", [], [], [], $this->transformHeadersToServerVars($headers), $raw);
    }

    public function test_start_payment_redirects_once_and_callback_marks_invoice_paid(): void
    {
        $invoice = $this->openInvoice();
        $payment = $this->startPayment($invoice);

        $this->assertSame('requires_action', $payment['status']);
        $this->assertStringStartsWith('https://payments.test/checkout/', $payment['redirect_url']);
        $this->assertSame($payment['id'], $this->startPayment($invoice)['id']);
        $this->assertSame(1, Payment::query()->count());

        $this->sendCallback(['callback_id' => 'cb_1', 'payment_id' => $payment['id'], 'status' => 'succeeded', 'amount' => $invoice->amount_remaining, 'currency' => 'usd'])
            ->assertOk()->assertJson(['received' => true]);

        $this->assertSame(PaymentStatus::Succeeded, Payment::query()->find($payment['id'])->status);
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertEqualsCanonicalizing(['payment.requires_action', 'payment.succeeded'], Event::query()->where('type', 'like', 'payment.%')->pluck('type')->all());
        $this->assertSame($invoice->id, Event::query()->where('type', 'invoice.payment_action_required')->sole()->object_id);

        $this->getJson("/v1/payments/{$payment['id']}?expand[]=invoice", $this->apiHeaders())
            ->assertOk()->assertJsonPath('amount_received', $invoice->amount_remaining)->assertJsonPath('invoice.id', $invoice->id);
    }

    public function test_failed_callback_records_failure_and_event(): void
    {
        $invoice = $this->openInvoice();
        $payment = $this->startPayment($invoice);

        $this->sendCallback(['callback_id' => 'cb_f', 'payment_id' => $payment['id'], 'status' => 'failed', 'failure_code' => 'card_declined', 'failure_message' => 'Declined'])->assertOk();

        $this->assertSame('card_declined', Payment::query()->find($payment['id'])->failure_code);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertTrue(Event::query()->where('type', 'payment.failed')->exists());
    }

    public function test_provider_failure_sets_invoice_last_payment_error_until_a_payment_succeeds(): void
    {
        $invoice = $this->openInvoice();
        $failed = $this->startPayment($invoice);
        $this->sendCallback(['callback_id' => 'cb_f', 'payment_id' => $failed['id'], 'status' => 'failed', 'failure_code' => 'card_declined', 'failure_message' => 'Declined'])->assertOk();

        $this->getJson("/v1/invoices/{$invoice->id}", $this->apiHeaders())
            ->assertJsonPath('last_payment_error', ['code' => 'card_declined', 'message' => 'Declined'])->assertJsonPath('attempted', true);

        $paid = $this->startPayment($invoice);
        $this->sendCallback(['callback_id' => 'cb_s', 'payment_id' => $paid['id'], 'status' => 'succeeded', 'amount' => $invoice->amount_remaining, 'currency' => 'usd'])->assertOk();

        $this->assertNull($invoice->fresh()->last_payment_error);
    }

    public function test_callbacks_must_be_signed_fresh_and_from_allowed_sources(): void
    {
        $this->freezeTime(); // the +-301s bounds must not drift across a second boundary
        $payment = $this->startPayment();
        $body = ['callback_id' => 'cb_s', 'payment_id' => $payment['id'], 'status' => 'succeeded'];

        $this->sendCallback($body, ['signature' => str_repeat('a', 64)])->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        $this->sendCallback($body, secret: 'wrong')->assertStatus(401);
        $this->sendCallback($body, ['timestamp' => now()->subSeconds(301)->getTimestamp()])->assertStatus(401)->assertJsonPath('error.code', 'timestamp_out_of_tolerance');
        $this->sendCallback($body, ['timestamp' => now()->addSeconds(301)->getTimestamp()])->assertStatus(401);
        $this->sendCallback($body, provider: 'nope')->assertStatus(404);

        // A body signed for one callback cannot be re-labelled as another.
        $raw = json_encode($body);
        $this->call('POST', '/webhooks/payments/fake', [], [], [], $this->transformHeadersToServerVars([
            'X-Timestamp' => (string) now()->getTimestamp(),
            'X-Signature' => CallbackGuard::sign($raw, self::SECRET, now()->getTimestamp()),
        ]), str_replace('cb_s', 'cb_other', $raw))->assertStatus(401);

        $this->assertSame(PaymentStatus::RequiresAction, Payment::query()->find($payment['id'])->status);
        $this->assertSame(0, ProviderCallback::query()->count());

        config(['billing.payments.providers.fake.allowed_ips' => ['10.9.0.0/16']]);
        app(PaymentManager::class)->forgetDrivers();
        $this->sendCallback($body)->assertStatus(403)->assertJsonPath('error.code', 'ip_not_allowed');

        config(['billing.payments.providers.fake.allowed_ips' => ['127.0.0.1']]);
        app(PaymentManager::class)->forgetDrivers();
        $this->sendCallback($body)->assertOk();
    }

    public function test_replayed_callback_is_rejected_and_not_processed_twice(): void
    {
        $payment = $this->startPayment();
        $body = ['callback_id' => 'cb_r', 'payment_id' => $payment['id'], 'status' => 'succeeded'];

        $this->sendCallback($body)->assertOk();
        $this->sendCallback($body)->assertStatus(409)->assertJsonPath('error.code', 'callback_replayed');

        $this->assertSame(1, Event::query()->where('type', 'payment.succeeded')->count());
        $this->assertSame(1, ProviderCallback::query()->where('provider', 'fake')->count());
    }

    public function test_callback_runs_in_the_payments_own_account_and_cannot_cross_providers(): void
    {
        $other = $this->createAccount('Other Co');
        $payment = $this->inMode(true, function () {
            $invoice = $this->openInvoice();

            return app(PaymentService::class)->start($invoice, 'fake');
        }, $other);

        $this->sendCallback(['callback_id' => 'cb_x', 'payment_id' => $payment->id, 'status' => 'succeeded'], provider: 'external', secret: 'ext_secret')
            ->assertStatus(404);

        $this->sendCallback(['callback_id' => 'cb_x', 'payment_id' => $payment->id, 'status' => 'succeeded'])->assertOk();

        $stored = Payment::withoutGlobalScopes()->find($payment->id);
        $this->assertSame(PaymentStatus::Succeeded, $stored->status);
        $this->assertSame($other->id, Event::withoutGlobalScopes()->where('type', 'payment.succeeded')->value('account_id'));
        $this->assertSame(0, Event::query()->where('type', 'payment.succeeded')->count());
        $this->assertFalse(app(BillingContext::class)->livemode());

        $this->getJson("/v1/payments/{$payment->id}", $this->apiHeaders())->assertStatus(404);
        $this->assertInstanceOf(Account::class, $other);
    }

    public function test_amount_mismatch_does_not_mark_the_invoice_paid(): void
    {
        $invoice = $this->openInvoice();
        $payment = $this->startPayment($invoice);

        $this->sendCallback(['callback_id' => 'cb_m', 'payment_id' => $payment['id'], 'status' => 'succeeded', 'amount' => 1])
            ->assertStatus(400)->assertJsonPath('error.code', 'amount_mismatch');

        $this->assertSame(PaymentStatus::RequiresAction, Payment::query()->find($payment['id'])->status);
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame(0, ProviderCallback::query()->count());
    }

    public function test_start_calls_the_provider_outside_any_transaction_we_opened(): void
    {
        $invoice = $this->openInvoice();
        $baseline = DB::transactionLevel();
        $during = null;
        $reply = ['reference' => 'gw_1', 'redirect_url' => 'https://pay.gateway.test/x', 'status' => 'requires_action'];

        Http::fake(function () use (&$during, &$reply) {
            $during = DB::transactionLevel();

            return Http::response($reply);
        });

        $payment = app(PaymentService::class)->start($invoice, 'external', ['return_url' => 'https://shop.test/back']);

        $this->assertSame($baseline, $during);
        $this->assertSame('gw_1', $payment->provider_reference);
        $this->assertSame('https://pay.gateway.test/x', $payment->redirect_url);

        $reply = ['reference' => 'gw_2', 'redirect_url' => 'javascript:alert(1)'];
        $unsafe = app(PaymentService::class)->start($this->openInvoice(), 'external');
        $this->assertSame(PaymentStatus::Failed, $unsafe->status);

        $reply = ['reference' => 'gw_1', 'redirect_url' => 'https://pay.gateway.test/y'];
        $this->assertSame('duplicate_reference', app(PaymentService::class)->start($this->openInvoice(), 'external')->failure_code);
    }

    public function test_refunds_are_recorded_against_the_refundable_amount(): void
    {
        $invoice = $this->openInvoice();
        $payment = $this->startPayment($invoice);
        $headers = $this->apiHeaders();
        $url = "/v1/payments/{$payment['id']}/refunds";

        $this->postJson($url, ['reference' => 're_ext_0'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'payment_not_refundable');

        $this->sendCallback(['callback_id' => 'cb_p', 'payment_id' => $payment['id'], 'status' => 'succeeded'])->assertOk();
        $total = $payment['amount'];

        $first = $this->postJson($url, ['reference' => 're_ext_1', 'amount' => 300, 'reason' => 'duplicate'], $headers)
            ->assertOk()->assertJsonPath('status', 'succeeded')->assertJsonPath('amount', 300)->json();
        $this->assertSame($first['id'], $this->postJson($url, ['reference' => 're_ext_1', 'amount' => 300], $headers)->json('id'));
        $this->postJson($url, ['reference' => 're_ext_1', 'amount' => 301], $headers)->assertStatus(409);

        $this->postJson($url, ['reference' => 're_ext_2', 'amount' => $total], $headers)->assertStatus(400)->assertJsonPath('error.code', 'amount_too_large');

        $pending = $this->postJson($url, ['reference' => 're_ext_3', 'status' => 'pending'], $headers)->assertOk()->json();
        $this->assertSame($total - 300, $pending['amount']);
        $this->getJson("/v1/payments/{$payment['id']}", $headers)->assertJsonPath('refunded_amount', 300);

        $this->postJson("{$url}/{$pending['id']}", ['status' => 'succeeded'], $headers)->assertOk()->assertJsonPath('status', 'succeeded');
        $this->assertSame(['status' => 'pending'], Event::query()->where('type', 'refund.updated')->sole()->previous_attributes);
        $this->getJson("/v1/payments/{$payment['id']}", $headers)->assertJsonPath('refunded_amount', $total);

        $event = Event::query()->where('type', 'payment.refunded')->orderByDesc('id')->first();
        $this->assertSame(['refunded_amount' => 300], $event->previous_attributes);
        $this->getJson($url, $headers)->assertJsonCount(2, 'data');
        $this->assertEqualsCanonicalizing([$first['id'], $pending['id']], Event::query()->where('type', 'refund.created')->pluck('object_id')->all());
        $this->getJson("{$url}/{$first['id']}", $this->apiHeaders(account: $this->createAccount('Mallory')))->assertStatus(404);
    }

    public function test_a_succeeded_refund_that_bounced_is_reversed_by_hand_and_unkept_money_is_flagged_again(): void
    {
        $headers = $this->apiHeaders();
        $kept = $this->startPayment();
        $this->sendCallback(['callback_id' => 'cb_k', 'payment_id' => $kept['id'], 'status' => 'succeeded'])->assertOk();
        $refund = $this->postJson("/v1/payments/{$kept['id']}/refunds", ['reference' => 'bank_re_1', 'amount' => 300], $headers)->assertOk()->json();
        $url = "/v1/payments/{$kept['id']}/refunds/{$refund['id']}";

        $this->postJson($url, ['status' => 'failed'], $headers)->assertOk()->assertJsonPath('status', 'failed');
        $this->postJson($url, ['status' => 'failed'], $headers)->assertOk();
        $this->postJson($url, ['status' => 'succeeded'], $headers)->assertStatus(409);

        $this->getJson("/v1/payments/{$kept['id']}", $headers)->assertJsonPath('refunded_amount', 0)->assertJsonPath('requires_refund_at', null);
        $this->assertSame(['status' => 'succeeded'], Event::query()->where('type', 'refund.updated')->sole()->previous_attributes);
        $this->assertSame(1, Event::query()->where('type', 'refund.failed')->count());

        // Money collected for a voided invoice was refunded, then the refund bounced: it needs a refund again.
        $invoice = $this->openInvoice();
        $unkept = $this->startPayment($invoice);
        app(InvoiceService::class)->void($invoice);
        $this->sendCallback(['callback_id' => 'cb_u', 'payment_id' => $unkept['id'], 'status' => 'succeeded'])->assertOk();
        $back = $this->postJson("/v1/payments/{$unkept['id']}/refunds", ['reference' => 'bank_re_2'], $headers)->assertOk()->json();
        $this->assertNull(Payment::query()->findOrFail($unkept['id'])->requires_refund_at);

        $this->postJson("/v1/payments/{$unkept['id']}/refunds/{$back['id']}", ['status' => 'canceled'], $headers)->assertOk()->assertJsonPath('status', 'canceled');

        $payment = Payment::query()->findOrFail($unkept['id']);
        $this->assertSame([0, true], [$payment->refunded_amount, $payment->requires_refund_at !== null]);
        $this->assertSame(2, Event::query()->where('type', 'payment.requires_refund')->where('object_id', $unkept['id'])->count());
    }

    public function test_payment_list_filters_and_key_scopes(): void
    {
        $first = $this->startPayment();
        $second = $this->startPayment();
        $headers = $this->apiHeaders();

        $this->getJson("/v1/payments?invoice={$first['invoice']}", $headers)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first['id']);
        $this->getJson("/v1/payments?customer={$second['customer']}&status=requires_action", $headers)->assertJsonPath('data.0.id', $second['id']);
        $this->getJson('/v1/payments?status=bogus', $headers)->assertStatus(400);

        $read = $this->restrictedHeaders(['payments' => 'read']);
        $this->getJson('/v1/payments', $read)->assertOk();
        $this->postJson('/v1/payments', ['invoice' => $first['invoice']], $read)->assertStatus(403);
    }
}
