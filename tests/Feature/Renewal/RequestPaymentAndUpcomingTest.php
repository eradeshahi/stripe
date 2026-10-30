<?php

namespace Tests\Feature\Renewal;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Payments\Providers\FakeProvider;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\Period;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

class RequestPaymentAndUpcomingTest extends TestCase
{
    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);
        FakeProvider::$nextOutcome = PaymentStatus::Succeeded;
    }

    private function subscription(array $attributes = []): Subscription
    {
        $subscription = Subscription::create($attributes + [
            'customer_id' => $this->makeCustomer()->id,
            'status' => SubscriptionStatus::Active,
            'collection_method' => 'charge_automatically',
            'currency' => 'usd',
            'billing_cycle_anchor' => $this->start,
            'current_period_start' => $this->start,
            'current_period_end' => $this->start->addDays(30),
        ]);

        SubscriptionItem::create(['subscription_id' => $subscription->id, 'price_id' => $this->makePrice()->id, 'quantity' => 1]);

        return $subscription;
    }

    private function openInvoice(Subscription $subscription): Invoice
    {
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->finalize($invoices->draftForSubscription(
            $subscription,
            BillingReason::SubscriptionCycle,
            advance: new Period($subscription->current_period_start, $subscription->current_period_end),
        ));
        $invoices->requestPayment($invoice);

        return $invoice->refresh();
    }

    private function upcoming(): Collection
    {
        return Event::query()->where('type', 'invoice.upcoming')->get();
    }

    public function test_request_payment_re_emits_without_moving_the_schedule(): void
    {
        $invoice = $this->openInvoice($this->subscription());
        $next = $invoice->next_payment_request_at;

        $this->travelTo($this->start->addHour());
        $this->postJson("/v1/invoices/{$invoice->id}/request_payment", [], $this->apiHeaders())->assertOk()->assertJsonPath('id', $invoice->id);

        $requests = Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)->orderBy('id')->get();
        $this->assertSame([1, 2], $requests->map(fn ($e) => $e->data['payment_request']['attempt'])->all());
        $this->assertTrue($invoice->refresh()->next_payment_request_at->eq($next));
    }

    public function test_request_payment_rejects_invoices_that_are_not_collectable_automatically(): void
    {
        $paid = $this->openInvoice($this->subscription());
        app(InvoiceService::class)->markPaid($paid, outOfBand: true);
        $this->postJson("/v1/invoices/{$paid->id}/request_payment", [], $this->apiHeaders())->assertStatus(400);

        $manual = $this->openInvoice($this->subscription(['collection_method' => 'send_invoice', 'days_until_due' => 7]));
        $this->postJson("/v1/invoices/{$manual->id}/request_payment", [], $this->apiHeaders())->assertStatus(400);

        $open = $this->openInvoice($this->subscription());
        $this->postJson("/v1/invoices/{$open->id}/request_payment", [], $this->restrictedHeaders(['invoices' => 'read']))->assertStatus(403);
    }

    public function test_upcoming_is_emitted_once_per_period_inside_the_window(): void
    {
        $subscription = $this->subscription();

        app(BillingEngine::class)->run();
        $this->assertCount(0, $this->upcoming());

        $this->travelTo($this->start->addDays(24));
        app(BillingEngine::class)->run();
        app(BillingEngine::class)->run();

        $this->assertCount(1, $this->upcoming());
        $data = $this->upcoming()->first()->data;
        $this->assertSame('upcoming', $data['billing_reason']);
        $this->assertSame(1000, $data['amount_due']);
        $this->assertNotNull($subscription->refresh()->upcoming_invoice_sent_at);
    }

    public function test_upcoming_resets_on_renewal_and_skips_ineligible_subscriptions(): void
    {
        $subscription = $this->subscription();
        $this->subscription(['cancel_at_period_end' => true]);
        $this->subscription(['collection_method' => 'send_invoice', 'days_until_due' => 7]);

        $this->travelTo($this->start->addDays(24));
        app(BillingEngine::class)->run();
        $this->assertCount(1, $this->upcoming());

        $this->travelTo($this->start->addDays(30)->addMinute());
        app(BillingEngine::class)->run();
        $this->assertNull($subscription->refresh()->upcoming_invoice_sent_at);

        $this->travelTo($this->start->addDays(54));
        app(BillingEngine::class)->run();
        $this->assertCount(2, $this->upcoming());
    }
}
