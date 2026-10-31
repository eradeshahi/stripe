<?php

namespace Tests\Feature\Probe;

use App\Billing\Support\DnsResolver;
use App\Models\Event;
use App\Models\InvoiceItem;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EventsWebhooksProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    /** @return array{0: string, 1: string} subscription id, open first invoice id */
    private function chargeAutomaticallySubscription(): array
    {
        $price = $this->makePrice();
        $customer = $this->postJson('/v1/customers', ['email' => 'a@example.com'], $this->apiHeaders())->json('id');
        $subscription = $this->postJson('/v1/subscriptions', [
            'customer' => $customer, 'items' => [['price' => $price->id]], 'payment_behavior' => 'allow_incomplete',
        ], $this->apiHeaders())->assertOk();

        return [$subscription->json('id'), $subscription->json('latest_invoice')];
    }

    public function test_payment_request_after_a_reported_hard_decline_is_not_retryable(): void
    {
        [, $invoice] = $this->chargeAutomaticallySubscription();

        $this->postJson("/v1/invoices/{$invoice}/payment_failed", ['failure_code' => 'stolen_card', 'failure_message' => 'Stolen'], $this->apiHeaders())->assertOk();
        $this->postJson("/v1/invoices/{$invoice}/request_payment", [], $this->apiHeaders())->assertOk();

        $request = Event::query()->where('type', 'invoice.payment_requested')->latest('id')->first()->data['payment_request'];
        $this->assertFalse($request['retryable']);
        $this->assertSame('stolen_card', $request['last_payment_error']['code'] ?? null);
    }

    public function test_invoice_payment_succeeded_carries_the_paid_invoice(): void
    {
        [, $invoice] = $this->chargeAutomaticallySubscription();

        $this->postJson("/v1/invoices/{$invoice}/pay", ['payment_reference' => 'ref_1'], $this->apiHeaders())->assertOk();

        $this->assertSame('paid', Event::query()->where('type', 'invoice.payment_succeeded')->first()->data['status']);
    }

    public function test_proration_invoice_items_emit_invoiceitem_created(): void
    {
        [$subscription] = $this->chargeAutomaticallySubscription();
        $item = $this->getJson("/v1/subscriptions/{$subscription}", $this->apiHeaders())->json('items.data.0.id');

        $this->postJson("/v1/subscriptions/{$subscription}", [
            'items' => [['id' => $item, 'quantity' => 2]], 'proration_behavior' => 'create_prorations',
        ], $this->apiHeaders())->assertOk();

        $pending = $this->getJson('/v1/invoiceitems?pending=true', $this->apiHeaders())->json('data');
        $this->assertNotEmpty($pending);
        $this->assertSame(count($pending), Event::query()->where('type', 'invoiceitem.created')->count());
    }

    public function test_events_of_a_test_clock_set_in_the_past_are_listed(): void
    {
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => now()->subDays(60)->getTimestamp()], $this->apiHeaders())->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'a@example.com', 'test_clock' => $clock], $this->apiHeaders())->assertOk()->json('id');

        $this->getJson('/v1/events?type=customer.created', $this->apiHeaders())->assertOk()
            ->assertJsonPath('data.0.data.object.id', $customer);
    }

    public function test_a_successful_resend_takes_the_event_out_of_delivery_success_false(): void
    {
        Http::fakeSequence('hooks.example.com/*')->push('down', 500)->push('ok', 200);
        $endpoint = $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.example.com/a', 'enabled_events' => ['customer.created']], $this->apiHeaders())->json('id');
        config(['billing.webhooks.test_backoff_seconds' => []]);

        $this->postJson('/v1/customers', ['email' => 'a@example.com'], $this->apiHeaders())->assertOk();
        $event = Event::query()->where('type', 'customer.created')->value('id');
        $this->assertSame([$event], array_column($this->getJson('/v1/events?delivery_success=false', $this->apiHeaders())->json('data'), 'id'));

        $this->postJson("/v1/events/{$event}/resend", ['webhook_endpoint' => $endpoint], $this->apiHeaders())->assertOk();
        $this->assertSame('succeeded', WebhookDelivery::query()->where('trigger', 'manual')->value('status'));

        $this->getJson('/v1/events?delivery_success=false', $this->apiHeaders())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_draft_invoice_update_reports_only_the_changed_fields(): void
    {
        $customer = $this->postJson('/v1/customers', ['email' => 'a@example.com', 'name' => 'Ann'], $this->apiHeaders())->json('id');
        $invoice = $this->postJson('/v1/invoices', ['customer' => $customer, 'collection_method' => 'send_invoice', 'days_until_due' => 7], $this->apiHeaders())->json('id');

        $this->postJson("/v1/invoices/{$invoice}", ['description' => 'Hello'], $this->apiHeaders())->assertOk();

        $this->assertSame(['description' => null], Event::query()->where('type', 'invoice.updated')->first()->previous_attributes);
    }

    public function test_canceling_a_subscription_announces_the_drafts_and_pending_items_it_deletes(): void
    {
        [$subscription] = $this->chargeAutomaticallySubscription();
        $sub = $this->getJson("/v1/subscriptions/{$subscription}", $this->apiHeaders());
        $customer = $sub->json('customer');
        $this->postJson("/v1/subscriptions/{$subscription}", ['items' => [['id' => $sub->json('items.data.0.id'), 'quantity' => 2]]], $this->apiHeaders())->assertOk();
        $item = InvoiceItem::query()->where('subscription_id', $subscription)->where('proration', true)->value('id');
        $draft = $this->postJson('/v1/invoices', ['customer' => $customer, 'subscription' => $subscription, 'pending_invoice_items_behavior' => 'exclude'], $this->apiHeaders())->json('id');

        $this->deleteJson("/v1/subscriptions/{$subscription}", [], $this->apiHeaders())->assertOk();

        $this->getJson("/v1/invoices/{$draft}", $this->apiHeaders())->assertNotFound();
        $this->assertTrue(Event::query()->where('type', 'invoice.deleted')->where('object_id', $draft)->exists());
        $this->assertTrue(Event::query()->where('type', 'invoiceitem.deleted')->where('object_id', $item)->exists());
    }

    public function test_subscription_created_event_names_the_first_invoice(): void
    {
        [$subscription, $invoice] = $this->chargeAutomaticallySubscription();

        $event = Event::query()->where('type', 'customer.subscription.created')->where('object_id', $subscription)->first();
        $this->assertSame($invoice, $event->data['latest_invoice']);
    }

    public function test_meter_created_event_carries_the_meter_status(): void
    {
        $this->postJson('/v1/billing/meters', ['display_name' => 'API', 'event_name' => 'api_calls', 'default_aggregation' => ['formula' => 'sum']], $this->apiHeaders())->assertOk();

        $this->assertSame('active', Event::query()->where('type', 'billing.meter.created')->first()->data['status']);
    }

    public function test_resend_response_reports_the_delivery_status(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);
        $endpoint = $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.example.com/a', 'enabled_events' => ['*']], $this->apiHeaders())->json('id');
        $this->postJson('/v1/customers', ['email' => 'a@example.com'], $this->apiHeaders())->assertOk();
        $event = Event::query()->where('type', 'customer.created')->value('id');

        $status = $this->postJson("/v1/events/{$event}/resend", ['webhook_endpoint' => $endpoint], $this->apiHeaders())->assertOk()->json('status');

        $this->assertContains($status, ['pending', 'succeeded']);
    }
}
