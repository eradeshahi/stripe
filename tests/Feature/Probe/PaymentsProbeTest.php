<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Payments\CallbackGuard;
use App\Billing\Services\PaymentService;
use App\Models\Invoice;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentsProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'billing.payments.providers.fake.webhook_secret' => 'fake_secret',
            'billing.payments.providers.external.endpoint' => 'https://gateway.test',
            'billing.payments.providers.external.webhook_secret' => 'ext_live',
            'billing.payments.providers.external.test.webhook_secret' => 'ext_test',
        ]);
    }

    private function openInvoice(): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
    }

    private function providerCallback(array $body, string $provider = 'fake', string $secret = 'fake_secret')
    {
        $raw = json_encode($body);
        $ts = now()->getTimestamp();

        return $this->call('POST', "/webhooks/payments/{$provider}", [], [], [], $this->transformHeadersToServerVars([
            'X-Timestamp' => (string) $ts,
            'X-Signature' => CallbackGuard::sign($raw, $secret, $ts),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]), $raw);
    }

    public function test_callback_amount_sent_as_string_still_blocks_a_mismatched_payment(): void
    {
        $invoice = $this->openInvoice();
        $payment = app(PaymentService::class)->start($invoice, 'fake');

        $this->providerCallback(['callback_id' => 'cb_str', 'payment_id' => $payment->id, 'status' => 'succeeded', 'amount' => '1', 'currency' => 'usd']);

        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_reporting_a_payment_cancels_the_invoices_open_provider_payment(): void
    {
        $invoice = $this->openInvoice();
        $payment = app(PaymentService::class)->start($invoice, 'fake');

        $this->postJson("/v1/invoices/{$invoice->id}/pay", ['payment_reference' => 'ch_1'], $this->apiHeaders())->assertOk();

        $this->assertSame(PaymentStatus::Canceled, $payment->fresh()->status);
    }

    public function test_provider_reference_already_used_in_another_mode_fails_the_payment_instead_of_crashing(): void
    {
        Http::fake(['*' => Http::response(['reference' => 'gw_7', 'redirect_url' => 'https://pay.gateway.test/7'])]);

        $this->inMode(true, fn () => app(PaymentService::class)->start($this->openInvoice(), 'external'));
        $invoice = $this->openInvoice();

        $this->postJson('/v1/payments', ['invoice' => $invoice->id, 'provider' => 'external'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('status', 'failed');
    }
}
