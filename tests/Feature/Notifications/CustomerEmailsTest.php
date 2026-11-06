<?php

namespace Tests\Feature\Notifications;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Jobs\SendCustomerNotification;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\SubscriptionService;
use App\Filament\Pages\BillingSettingsPage;
use App\Mail\CustomerNotificationMail;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerEmailsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
    }

    private function openInvoice(?Customer $customer = null, string $method = 'send_invoice'): array
    {
        $customer ??= $this->makeCustomer();
        $h = $this->apiHeaders();

        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 5000, 'currency' => 'usd'], $h)->assertOk();
        $draft = $this->postJson('/v1/invoices', [
            'customer' => $customer->id, 'pending_invoice_items_behavior' => 'include', 'collection_method' => $method,
        ] + ($method === 'send_invoice' ? ['days_until_due' => 7] : []), $h)->assertOk()->json();

        return $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $h)->assertOk()->json();
    }

    private function sentTypes(): array
    {
        return Mail::sent(CustomerNotificationMail::class)->map(fn ($m) => $m->template)->values()->all();
    }

    public function test_finalized_invoice_emails_the_customer_with_hosted_and_pdf_links_once(): void
    {
        $invoice = $this->openInvoice();

        Mail::assertSent(CustomerNotificationMail::class, function (CustomerNotificationMail $mail) use ($invoice) {
            return $mail->hasTo('jenny@example.com')
                && $mail->template === 'invoice-finalized'
                && str_contains($mail->render(), $invoice['hosted_invoice_url'])
                && str_contains($mail->render(), $invoice['hosted_invoice_url'].'/pdf')
                && str_contains($mail->render(), '50.00 USD');
        });

        $event = Event::query()->where('type', 'invoice.finalized')->firstOrFail();
        SendCustomerNotification::dispatchSync($event->id);

        $this->assertSame(1, collect($this->sentTypes())->where(fn ($v) => $v === 'invoice-finalized')->count());
    }

    public function test_payment_failed_and_requests_follow_collection_method_and_toggles(): void
    {
        $h = $this->apiHeaders();
        $auto = $this->openInvoice(null, 'charge_automatically');

        $this->assertSame(['invoice-finalized'], $this->sentTypes());
        $this->postJson("/v1/invoices/{$auto['id']}/payment_failed", ['failure_message' => 'Card declined'], $h)->assertOk();
        $this->assertSame(['invoice-finalized', 'invoice-payment-failed'], $this->sentTypes());

        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.finalized' => 'false']], $h)->assertOk()
            ->assertJson(['customer_emails' => ['invoice.finalized' => false, 'invoice.payment_failed' => true]]);

        Mail::fake();
        $this->openInvoice(null, 'send_invoice');
        $this->assertSame([], $this->sentTypes());

        $requested = Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $auto['id'])->firstOrFail();
        SendCustomerNotification::dispatchSync($requested->id);
        $this->assertSame([], $this->sentTypes());

        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.payment_requested' => true]], $h)->assertOk();
        SendCustomerNotification::dispatchSync($requested->id);
        $this->assertSame(['invoice-payment-requested'], $this->sentTypes());
    }

    public function test_customers_without_email_and_foreign_objects_get_nothing(): void
    {
        $this->openInvoice($this->makeCustomer(['email' => null]));
        $this->assertSame([], $this->sentTypes());

        $other = $this->createAccount('Other Co');
        $foreign = $this->inMode(false, fn () => Invoice::query()->latest('created_at')->firstOrFail()->id);
        $event = $this->inMode(false, fn () => Event::create([
            'type' => 'invoice.finalized', 'object_id' => $foreign, 'data' => [], 'api_version' => 'x', 'pending_webhooks' => 0,
        ], ), $other);

        SendCustomerNotification::dispatchSync($event->id);

        $this->assertSame([], $this->sentTypes());
    }

    public function test_trial_ending_and_canceled_subscription_emails(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        $subscription = $this->makeSubscription(null, null, ['trial_end' => now()->addDays(2)->getTimestamp()]);
        $this->assertSame(SubscriptionStatus::Trialing, $subscription->status);

        $event = $this->inMode(false, fn () => app(EventRecorder::class)
            ->record('customer.subscription.trial_will_end', $subscription));
        $this->assertNotNull($event);
        $this->assertSame(['trial-will-end'], $this->sentTypes());

        app(SubscriptionService::class)->cancel($subscription->refresh());
        $this->assertSame(['trial-will-end', 'subscription-canceled'], $this->sentTypes());
        $this->assertSame(SubscriptionStatus::Canceled, Subscription::query()->find($subscription->id)->status);
        Mail::sent(CustomerNotificationMail::class)->each(fn ($mail) => $this->assertStringContainsString('Jenny Rosen', $mail->render()));
    }

    public function test_dashboard_page_saves_the_toggles(): void
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin,
        ]);
        $this->actingAs($user);

        Livewire::test(BillingSettingsPage::class)
            ->assertFormSet(['payment_request_emails' => 'auto'])
            ->fillForm(['customer_emails_enabled' => ['invoice.finalized'], 'payment_request_emails' => 'all'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['invoice.finalized' => true, 'invoice.payment_requested' => true, 'invoice.payment_failed' => false, 'invoice.paid' => false, 'credit_note.created' => false, 'customer.subscription.trial_will_end' => false, 'customer.subscription.deleted' => false],
            BillingSettings::current()->customerEmails(),
        );
    }

    public function test_settings_validate_toggles(): void
    {
        $h = $this->apiHeaders();

        $this->getJson('/v1/billing_settings', $h)->assertOk()
            ->assertJson(['customer_emails' => ['invoice.finalized' => true, 'invoice.payment_requested' => null]]);
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.voided' => true]], $h)->assertStatus(400);
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.finalized' => 'maybe']], $h)->assertStatus(400);
    }
}
