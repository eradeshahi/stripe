<?php

namespace Tests\Feature\Notifications;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Jobs\SendCustomerNotification;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\PortalSessionService;
use App\Billing\Services\SubscriptionService;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Filament\Pages\BillingSettingsPage;
use App\Mail\CustomerNotificationMail;
use App\Models\BillingSettings;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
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
        config(['billing.sandbox.email_customers' => true]);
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
            ['invoice.finalized' => true, 'invoice.payment_requested' => true, 'invoice.payment_failed' => false, 'invoice.paid' => false, 'credit_note.created' => false, 'customer.subscription.trial_will_end' => false, 'customer.subscription.deleted' => false, 'invoice.upcoming' => false, 'payment_method.card_expiring' => false, 'refund.succeeded' => false],
            BillingSettings::current()->customerEmails(),
        );

        Livewire::test(BillingSettingsPage::class)
            ->fillForm(['customer_emails_enabled' => ['invoice.upcoming', 'refund.succeeded'], 'renewal_reminder_days' => '15'])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = BillingSettings::current();
        $this->assertSame(15, $settings->renewal_reminder_days);
        $this->assertSame([true, false, true], [$settings->customerEmails()['invoice.upcoming'], $settings->customerEmails()['payment_method.card_expiring'], $settings->customerEmails()['refund.succeeded']]);
    }

    public function test_settings_validate_toggles(): void
    {
        $h = $this->apiHeaders();

        $this->getJson('/v1/billing_settings', $h)->assertOk()
            ->assertJson(['renewal_reminder_days' => 7, 'customer_emails' => [
                'invoice.finalized' => true, 'invoice.payment_requested' => null,
                'invoice.upcoming' => false, 'payment_method.card_expiring' => false, 'refund.succeeded' => false,
            ]]);
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.voided' => true]], $h)->assertStatus(400);
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.finalized' => 'maybe']], $h)->assertStatus(400);
        $this->postJson('/v1/billing_settings', ['renewal_reminder_days' => 5], $h)->assertStatus(400)->assertJsonPath('error.param', 'renewal_reminder_days');
        $this->postJson('/v1/billing_settings', ['renewal_reminder_days' => '30'], $h)->assertOk()->assertJsonPath('renewal_reminder_days', 30);
    }

    public function test_renewal_reminder_goes_out_once_before_a_renewal_that_bills(): void
    {
        $h = $this->apiHeaders();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 12:00:00'));
        $price = $this->makePrice(['unit_amount' => 1500]);
        $paid = function (Subscription $subscription) use ($h): Subscription {
            $this->postJson('/v1/invoices/'.Invoice::query()->where('subscription_id', $subscription->id)->value('id').'/pay', ['payment_reference' => 'p_'.$subscription->id], $h)->assertOk();

            return $subscription;
        };
        $subscription = $paid($this->makeSubscription(null, [['price' => $price->id, 'quantity' => 2]]));
        $paid($this->makeSubscription($this->makeCustomer(['email' => 'ending@example.com']), $price))->update(['cancel_at_period_end' => true]);
        $paid($this->makeSubscription($this->makeCustomer(['email' => 'paused@example.com']), $price))->update(['pause_collection_behavior' => 'void']);
        Mail::fake();

        $this->travelTo(CarbonImmutable::parse('2026-11-24 13:00:00'));
        $this->artisan('billing:advance')->assertExitCode(0);
        $this->assertSame([], $this->sentTypes());

        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.upcoming' => true]], $h)->assertOk();
        $this->artisan('billing:advance')->assertExitCode(0);
        $this->artisan('billing:advance')->assertExitCode(0);

        $this->assertSame(['subscription-renewal-reminder'], $this->sentTypes());
        Mail::assertSent(CustomerNotificationMail::class, function (CustomerNotificationMail $mail) use ($subscription) {
            $html = $mail->render();

            return $mail->hasTo('jenny@example.com')
                && $mail->mailSubject === 'Your subscription renews on '.$subscription->current_period_end->format('M j, Y')
                && str_contains($html, '30.00 USD')
                && str_contains($html, 'Pro plan × 2')
                && preg_match('#/p/[A-Za-z0-9]{48}#', $html) === 1;
        });
        $this->assertNotNull($subscription->refresh()->renewal_reminder_sent_at);

        preg_match('#/p/[A-Za-z0-9]{48}#', Mail::sent(CustomerNotificationMail::class)->first()->render(), $link);
        $this->travelTo(now()->addDays(6));
        // A mail scanner fetching the link only gets the button page; pressing it opens the portal once.
        $this->get($link[0])->assertOk()->assertSee(__('Open portal'))->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($link[0])->assertOk();
        $this->post($link[0])->assertRedirect('/portal');
        $this->post($link[0])->assertStatus(410);

        preg_match('#/p/[A-Za-z0-9]{48}#', $this->inMode(false, fn () => app(PortalSessionService::class)->emailLink($subscription->customer)), $other);
        $this->inMode(false, fn () => $subscription->customer->delete());
        $this->get($other[0])->assertStatus(410);
        $this->post($other[0])->assertStatus(410);
    }

    public function test_renewal_reminder_follows_the_test_clock_once_per_period_in_the_customer_language(): void
    {
        $h = $this->apiHeaders();
        $start = CarbonImmutable::parse('2025-01-15 12:00:00');
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['invoice.upcoming' => true], 'renewal_reminder_days' => 3], $h)->assertOk();
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => $start->getTimestamp()], $h)->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'clock@example.com', 'preferred_locales' => ['fa'], 'test_clock' => $clock], $h)->json('id');
        $sub = $this->postJson('/v1/subscriptions', [
            'customer' => $customer, 'items' => [['price' => $this->makePrice()->id]],
            'collection_method' => 'charge_automatically', 'payment_behavior' => 'allow_incomplete',
        ], $h)->assertOk()->json();
        $this->postJson("/v1/invoices/{$sub['latest_invoice']}/pay", ['payment_reference' => 'first'], $h)->assertOk();
        Mail::fake();

        $this->artisan('billing:advance')->assertExitCode(0);
        $advance = fn (string $to) => $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => $start->modify($to)->getTimestamp()], $h)->assertOk();
        $advance('+27 days');
        $this->assertSame([], $this->sentTypes());

        $advance('+29 days');
        $this->assertSame(['subscription-renewal-reminder'], $this->sentTypes());
        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => $mail->locale === 'fa'
            && str_contains($mail->render(), 'dir="rtl"')
            && $mail->mailSubject === Locale::run('fa', fn () => __('Your subscription renews on :date', ['date' => LocalDate::date($sub['current_period_end'])])));

        $advance('+31 days');
        $renewal = Invoice::query()->where('subscription_id', $sub['id'])->where('status', 'open')->value('id');
        $this->postJson("/v1/invoices/{$renewal}/pay", ['payment_reference' => 'second'], $h)->assertOk();
        $reminders = fn () => collect($this->sentTypes())->filter(fn ($type) => $type === 'subscription-renewal-reminder')->count();
        $this->assertSame(1, $reminders());

        $advance('+2 months +1 day');
        $this->assertSame(2, $reminders());
    }

    public function test_expiring_card_reminder_once_per_card_and_expiry_for_the_card_a_subscription_is_charged_to(): void
    {
        $h = $this->apiHeaders();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00'));
        $card = fn (Customer $customer, int $month, int $year) => $this->makePaymentMethod($customer, [
            'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => $month, 'exp_year' => $year],
        ]);

        $jenny = $this->makeCustomer(['name' => '[Update your card](https://evil.example)']);
        $expiring = $card($jenny, 12, 2026);
        $this->makeSubscription($jenny, null, ['default_payment_method' => $expiring->id]);

        $covered = $this->makeCustomer(['email' => 'covered@example.com']);
        $card($covered, 12, 2026);
        $covered->update(['invoice_settings' => ['default_payment_method' => $card($covered, 1, 2030)->id]]);
        $this->makeSubscription($covered);

        $later = $this->makeCustomer(['email' => 'later@example.com']);
        $later->update(['invoice_settings' => ['default_payment_method' => $card($later, 1, 2027)->id]]);
        $this->makeSubscription($later);

        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => CarbonImmutable::parse('2025-01-15')->getTimestamp()], $h)->json('id');
        $clocked = Customer::query()->findOrFail($this->postJson('/v1/customers', ['email' => 'clock@example.com', 'test_clock' => $clock], $h)->json('id'));
        $clocked->update(['invoice_settings' => ['default_payment_method' => $card($clocked, 2, 2025)->id]]);
        $this->makeSubscription($clocked);
        Mail::fake();

        $this->artisan('billing:emails:expiring-cards')->assertExitCode(0);
        $this->assertSame([], $this->sentTypes());

        $this->postJson('/v1/billing_settings', ['customer_emails' => ['payment_method.card_expiring' => true]], $h)->assertOk();
        $this->artisan('billing:emails:expiring-cards')->assertExitCode(0);
        $this->artisan('billing:emails:expiring-cards')->assertExitCode(0);

        $this->assertSame(['card-expiring', 'card-expiring'], $this->sentTypes());
        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => $mail->hasTo('clock@example.com'));
        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => $mail->hasTo('jenny@example.com')
            && str_contains($mail->render(), 'Visa card ending in 4242 expires at the end of 12/2026')
            && str_contains($mail->render(), '/p/')
            && ! str_contains($mail->render(), 'href="https://evil.example"'));
    }

    public function test_refund_receipt_only_for_succeeded_refunds_once_each(): void
    {
        $h = $this->apiHeaders();
        $invoice = Invoice::query()->findOrFail($this->openInvoice()['id']);
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake', 'provider_reference' => 'prov_rf',
            'amount' => 5000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        app(InvoiceService::class)->markPaid($invoice, $payment);
        $url = "/v1/payments/{$payment->id}/refunds";
        $this->postJson($url, ['reference' => 're_off', 'amount' => 100], $h)->assertOk();
        $this->postJson('/v1/billing_settings', ['customer_emails' => ['refund.succeeded' => true]], $h)->assertOk();
        Mail::fake();

        $pending = $this->postJson($url, ['reference' => 're_pending', 'amount' => 300, 'status' => 'pending'], $h)->assertOk()->json('id');
        $failing = $this->postJson($url, ['reference' => 're_failing', 'amount' => 200, 'status' => 'pending'], $h)->assertOk()->json('id');
        $this->postJson("{$url}/{$failing}", ['status' => 'failed'], $h)->assertOk();
        $this->assertSame([], $this->sentTypes());

        $this->postJson("{$url}/{$pending}", ['status' => 'succeeded'], $h)->assertOk();
        $now = $this->postJson($url, ['reference' => 're_now', 'amount' => 400], $h)->assertOk()->json('id');
        Event::query()->whereIn('object_id', [$pending, $now])->pluck('id')->each(fn (string $id) => SendCustomerNotification::dispatchSync($id));

        $this->assertSame(['refund-succeeded', 'refund-succeeded'], $this->sentTypes());
        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail) => $mail->mailSubject === 'Refund from Acme'
            && str_contains($mail->render(), '3.00 USD')
            && str_contains($mail->render(), "It refunds your payment of 50.00 USD for invoice {$invoice->number}.")
            && str_contains($mail->render(), $invoice->hostedUrl()));
    }
}
