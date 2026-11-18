<?php

namespace Tests\Feature\Invoices;

use App\Mail\CustomerNotificationMail;
use App\Models\CreditNote;
use App\Models\Invoice;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class HostedCreditNoteTest extends TestCase
{
    /** @return array{0: CreditNote, 1: string} */
    private function creditNote(array $customerExtra = [], string $currency = 'usd', int $amount = 10000): array
    {
        $h = $this->apiHeaders();
        $customer = $this->makeCustomer($customerExtra);

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => $amount, 'currency' => $currency, 'description' => 'Seats'], $h)->assertOk();
        $draft = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include'], $h)->assertOk()->json();
        $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $h)->assertOk();
        $id = $this->postJson('/v1/credit_notes', ['invoice' => $draft['id'], 'amount' => 2500, 'memo' => 'Goodwill'], $h)->assertOk()->json('id');

        return [CreditNote::query()->findOrFail($id), $draft['id']];
    }

    public function test_page_resolves_through_the_token_with_security_headers_and_links(): void
    {
        Mail::fake();
        config(['billing.sandbox.email_customers' => true]); // checks email content, not the test-mode recipient rule
        [$note, $invoiceId] = $this->creditNote();

        $page = $this->get("/cn/{$note->hosted_token}")->assertOk()
            ->assertSee('INV-000001-CN-01')->assertSee('25.00 USD')->assertSee('Goodwill')
            ->assertSee("/cn/{$note->hosted_token}/pdf", false)->assertSee('noindex, nofollow', false);
        $this->assertSame('noindex, nofollow', $page->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame('DENY', $page->headers->get('X-Frame-Options'));
        $page->assertSee('/i/'.Invoice::query()->findOrFail($invoiceId)->hosted_token, false);

        $this->get("/i/{$note->invoice->hosted_token}")->assertOk()->assertSee("/cn/{$note->hosted_token}", false);
        $this->get("/cn/{$note->hosted_token}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get('/cn/'.str_repeat('a', 64))->assertNotFound();
        $this->get('/cn/short')->assertNotFound();

        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => str_contains($mail->render(), "/cn/{$note->hosted_token}\""));
        $this->assertArrayNotHasKey('hosted_credit_note_url', $this->getJson("/v1/credit_notes/{$note->id}", $this->apiHeaders())->json());
    }

    public function test_page_is_persian_and_right_to_left_for_a_persian_customer(): void
    {
        [$note] = $this->creditNote(['preferred_locales' => ['fa']], 'irr', 1250000);

        $page = $this->get("/cn/{$note->hosted_token}")->assertOk();
        $page->assertSee('dir="rtl"', false)->assertSee('lang="fa"', false)->assertSee('دانلود PDF')->assertSee('ریال')->assertDontSee('Download PDF');
        $this->assertMatchesRegularExpression('/[۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2}/u', $page->getContent());
    }

    public function test_test_mode_banner(): void
    {
        [$note] = $this->creditNote();

        $this->get("/cn/{$note->hosted_token}")->assertSee('Test mode: this credit note is not real.');
    }
}
