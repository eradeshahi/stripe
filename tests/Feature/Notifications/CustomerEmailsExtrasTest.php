<?php

namespace Tests\Feature\Notifications;

use App\Billing\Jobs\SendCustomerNotification;
use App\Mail\CustomerNotificationMail;
use App\Models\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CustomerEmailsExtrasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['billing.sandbox.email_customers' => true]);
    }

    private function openInvoice(): array
    {
        $h = $this->apiHeaders();
        $customer = $this->makeCustomer();

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'usd'], $h)->assertOk();
        $draft = $this->postJson('/v1/invoices', [
            'customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => 'send_invoice', 'days_until_due' => 7,
        ], $h)->assertOk()->json();

        return $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $h)->assertOk()->json();
    }

    private function sentTypes(): array
    {
        return Mail::sent(CustomerNotificationMail::class)->map(fn ($m) => $m->template)->values()->all();
    }

    public function test_send_and_resend_email_the_invoice_once_per_send(): void
    {
        $h = $this->apiHeaders();
        $invoice = $this->openInvoice();
        Mail::fake();

        $this->postJson("/v1/invoices/{$invoice['id']}/send", [], $h)->assertOk();
        $this->assertSame(['invoice-sent'], $this->sentTypes());

        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => $mail->hasTo('jenny@example.com')
            && str_contains($mail->render(), $invoice['hosted_invoice_url'])
            && str_contains($mail->render(), '50.00 USD'));

        $event = Event::query()->where('type', 'invoice.sent')->firstOrFail();
        SendCustomerNotification::dispatchSync($event->id);
        $this->assertSame(['invoice-sent'], $this->sentTypes());

        $this->postJson("/v1/invoices/{$invoice['id']}/send", [], $h)->assertOk();
        $this->assertSame(['invoice-sent', 'invoice-sent'], $this->sentTypes());
    }

    public function test_receipt_is_sent_on_payment_and_respects_the_toggle(): void
    {
        $h = $this->apiHeaders();
        $first = $this->openInvoice();
        $second = $this->openInvoice();
        Mail::fake();

        $this->postJson("/v1/invoices/{$first['id']}/pay", ['payment_reference' => 'ref_1'], $h)->assertOk();
        $this->assertSame(['invoice-paid'], $this->sentTypes());

        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.paid' => false]], $h)->assertOk();
        $this->postJson("/v1/invoices/{$second['id']}/pay", ['payment_reference' => 'ref_2'], $h)->assertOk();
        $this->assertSame(['invoice-paid'], $this->sentTypes());
    }

    public function test_credit_note_email_depends_on_email_type_and_toggle(): void
    {
        $h = $this->apiHeaders();
        $invoice = $this->openInvoice();
        Mail::fake();

        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 1000, 'email_type' => 'none'], $h)->assertOk();
        $this->assertSame([], $this->sentTypes());

        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 1000], $h)->assertOk();
        $this->assertSame(['credit-note-created'], $this->sentTypes());
        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => str_contains($mail->render(), '10.00 USD'));

        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 500, 'email_type' => 'bogus'], $h)->assertStatus(400);

        $this->postJson('/v1/billing_settings', ['customer_emails' => ['credit_note.created' => false]], $h)->assertOk();
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 500], $h)->assertOk();
        $this->assertSame(['credit-note-created'], $this->sentTypes());
    }
}
