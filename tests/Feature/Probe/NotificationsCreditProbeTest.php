<?php

namespace Tests\Feature\Probe;

use App\Billing\Services\BillingEngine;
use App\Mail\CustomerNotificationMail;
use App\Models\InvoiceItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotificationsCreditProbeTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config(['billing.sandbox.email_customers' => true]); // checks email content, not the test-mode recipient rule
        $this->start = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->start);
    }

    private function mails(string $template): array
    {
        return Mail::sent(CustomerNotificationMail::class)->filter(fn ($m) => $m->template === $template)->values()->all();
    }

    public function test_cancel_with_prorate_keeps_the_unused_time_credit(): void
    {
        $h = $this->apiHeaders();
        $subscription = $this->makeSubscription(null, $this->makePrice(['unit_amount' => 3000]));
        $this->postJson("/v1/invoices/{$subscription->latest_invoice_id}/pay", ['payment_reference' => 'ref-1'], $h)->assertOk();

        $this->travelTo($this->start->addDays(10));
        $this->deleteJson("/v1/subscriptions/{$subscription->id}", ['prorate' => true], $h)->assertOk()->assertJsonPath('status', 'canceled');

        $credit = InvoiceItem::query()->where('customer_id', $subscription->customer_id)->whereNull('invoice_id')->sum('amount');
        $this->assertLessThan(0, (int) $credit, 'prorate=true without invoice_now must leave a pending proration credit');
    }

    public function test_incomplete_phase_payment_request_repeats_are_not_emailed(): void
    {
        $h = $this->apiHeaders();
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.payment_requested' => true]], $h)->assertOk();
        $this->makeSubscription(null, null, ['collection_method' => 'charge_automatically', 'payment_behavior' => 'default_incomplete']);
        $this->assertCount(1, $this->mails('invoice-payment-requested'));

        foreach ([6, 12, 18] as $hours) {
            $this->travelTo($this->start->addHours($hours));
            app(BillingEngine::class)->run();
        }

        $this->assertCount(1, $this->mails('invoice-payment-requested'));
    }

    public function test_resending_an_invoice_after_its_hosted_link_expired_emails_a_working_link(): void
    {
        $h = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'usd'], $h)->assertOk();
        $id = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => 'send_invoice', 'days_until_due' => 7], $h)->json('id');
        $this->postJson("/v1/invoices/{$id}/finalize", [], $h)->assertOk();

        $this->travelTo($this->start->addDays(45));
        $this->postJson("/v1/invoices/{$id}/send", [], $h)->assertOk()->assertJsonPath('status', 'open');

        $mail = $this->mails('invoice-sent')[0];
        $this->get($mail->data['hostedUrl'])->assertOk();
    }

    public function test_credit_note_refund_cannot_exceed_what_the_customer_paid(): void
    {
        $h = $this->apiHeaders();
        $customer = $this->makeCustomer();
        $this->postJson("/v1/customers/{$customer->id}/balance_transactions", ['amount' => -400, 'currency' => 'usd'], $h)->assertOk();
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 1000, 'currency' => 'usd'], $h)->assertOk();
        $id = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => 'send_invoice', 'days_until_due' => 7], $h)->json('id');
        $this->postJson("/v1/invoices/{$id}/finalize", [], $h)->assertOk()->assertJsonPath('amount_due', 600);
        $this->postJson("/v1/invoices/{$id}/pay", ['payment_reference' => 'ref-600'], $h)->assertOk()->assertJsonPath('amount_paid', 600);

        $this->postJson('/v1/credit_notes', ['invoice' => $id, 'amount' => 1000, 'refund_amount' => 1000, 'refund_reference' => 're_ext'], $h)
            ->assertStatus(400);
    }
}
