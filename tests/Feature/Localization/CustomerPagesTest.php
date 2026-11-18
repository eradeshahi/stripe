<?php

namespace Tests\Feature\Localization;

use App\Mail\CustomerNotificationMail;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CustomerPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sessions and links that take a payment now need a gateway (docs/features/payment-gateways.md).
        config(['billing.payments.default' => 'fake']);
    }

    private function finalizedInvoice(Customer $customer, string $currency = 'irr', int $amount = 1250000): Invoice
    {
        $h = $this->apiHeaders();

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => $amount, 'currency' => $currency], $h)->assertOk();
        $draft = $this->postJson('/v1/invoices', [
            'customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => 'send_invoice', 'days_until_due' => 7,
        ], $h)->assertOk()->json();
        $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $h)->assertOk();

        return Invoice::query()->findOrFail($draft['id']);
    }

    public function test_hosted_invoice_is_right_to_left_and_persian_for_a_persian_customer(): void
    {
        $invoice = $this->finalizedInvoice($this->makeCustomer(['preferred_locales' => ['fa']]));

        $page = $this->get("/i/{$invoice->hosted_token}")->assertOk();

        $page->assertSee('dir="rtl"', false)->assertSee('lang="fa"', false)
            ->assertSee('Vazirmatn', false)
            ->assertSee('۱٬۲۵۰٬۰۰۰ ریال')
            ->assertSee('دانلود PDF')
            ->assertSee('سررسید')
            ->assertDontSee('Download PDF');
        $this->assertMatchesRegularExpression('/سررسید [۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2}/u', $page->getContent());
    }

    public function test_hosted_pages_fall_back_to_the_account_language_and_english_by_default(): void
    {
        $customer = $this->makeCustomer();
        $invoice = $this->finalizedInvoice($customer, 'usd', 4200);

        $this->get("/i/{$invoice->hosted_token}")->assertOk()->assertSee('dir="ltr"', false)->assertSee('Download PDF')->assertSee('42.00 USD');

        $this->billingAccount()->update(['locale' => 'fa']);
        $this->get("/i/{$invoice->hosted_token}")->assertOk()->assertSee('dir="rtl"', false)->assertSee('دانلود PDF');

        $customer->update(['preferred_locales' => ['en']]);
        $this->get("/i/{$invoice->hosted_token}")->assertOk()->assertSee('dir="ltr"', false)->assertSee('Download PDF');
    }

    public function test_pdf_and_expired_link_are_localized(): void
    {
        $invoice = $this->finalizedInvoice($this->makeCustomer(['preferred_locales' => ['fa']]));

        $this->get("/i/{$invoice->hosted_token}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->travelTo(now()->addDays(40));
        $this->get("/i/{$invoice->hosted_token}")->assertStatus(410)->assertSee('dir="rtl"', false)->assertSee('این پیوند منقضی شده است');
    }

    public function test_customer_email_subject_and_body_use_the_customer_language(): void
    {
        Mail::fake();
        config(['billing.sandbox.email_customers' => true]); // checks email content, not the test-mode recipient rule

        $invoice = $this->finalizedInvoice($this->makeCustomer(['preferred_locales' => ['fa']]));

        Mail::assertSent(CustomerNotificationMail::class, function (CustomerNotificationMail $mail) use ($invoice) {
            $html = $mail->render();

            return $mail->mailSubject === "فاکتور {$invoice->number} از Acme"
                && $mail->locale === 'fa'
                && str_contains($html, 'dir="rtl"')
                && str_contains($html, '۱٬۲۵۰٬۰۰۰ ریال')
                && str_contains($html, 'مشاهده و پرداخت فاکتور');
        });

        $other = $this->finalizedInvoice($this->makeCustomer(['email' => 'en@example.com']), 'usd', 5000);

        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => $mail->hasTo('en@example.com') && $mail->mailSubject === "Invoice {$other->number} from Acme");
    }

    public function test_checkout_page_is_localized(): void
    {
        $customer = $this->makeCustomer(['preferred_locales' => ['fa']]);
        $price = $this->makePrice(['currency' => 'irr', 'unit_amount' => 500000]);
        $session = $this->postJson('/v1/checkout/sessions', [
            'mode' => 'subscription', 'customer' => $customer->id, 'line_items' => [['price' => $price->id, 'quantity' => 1]],
            'success_url' => 'https://example.com/ok', 'cancel_url' => 'https://example.com/no',
        ], $this->apiHeaders())->assertOk()->json();

        $this->get(parse_url($session['url'], PHP_URL_PATH))->assertOk()
            ->assertSee('dir="rtl"', false)->assertSee('اشتراک')->assertSee('۵۰۰٬۰۰۰ ریال');
    }
}
