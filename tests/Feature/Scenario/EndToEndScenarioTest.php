<?php

namespace Tests\Feature\Scenario;

use App\Billing\Services\WebhookSigner;
use App\Billing\Support\AccountProvisioner;
use App\Billing\Support\DnsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EndToEndScenarioTest extends TestCase
{
    private const URL = 'https://hooks.acme.example/billing';

    private CarbonImmutable $start;

    /** @var array<string, string> */
    private array $acme;

    /** @var array<string, string> */
    private array $globex;

    /** @var array<string, string> */
    private array $acmeLive;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($this->start);

        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['*' => Http::response('ok')]);

        $provisioner = app(AccountProvisioner::class);
        $acme = $provisioner->create('Acme Inc', 'owner@acme.test');
        $this->acme = ['Authorization' => 'Bearer '.$acme['test_key']];
        $this->acmeLive = ['Authorization' => 'Bearer '.$acme['live_key']];
        $this->globex = ['Authorization' => 'Bearer '.$provisioner->create('Globex', 'owner@globex.test')['test_key']];
    }

    /** @return array{customer: string, price: string, invoice: string, subscription: string} */
    private function onboard(array $settings = []): array
    {
        $this->postJson('/v1/billing_settings', $settings, $this->acme)->assertOk();

        $endpoint = $this->postJson('/v1/webhook_endpoints', ['url' => self::URL, 'enabled_events' => ['*']], $this->acme)->assertOk();
        $this->secret = $endpoint->json('secret');

        $this->postJson('/v1/coupons', ['id' => 'LAUNCH10', 'percent_off' => 10, 'duration' => 'forever'], $this->acme)->assertOk();
        $customer = $this->postJson('/v1/customers', ['email' => 'jenny@example.com', 'name' => 'Jenny Rosen'], $this->acme)->assertOk()->json('id');
        $product = $this->postJson('/v1/products', ['name' => 'Pro plan'], $this->acme)->assertOk()->json('id');
        $price = $this->postJson('/v1/prices', [
            'product' => $product, 'currency' => 'usd', 'unit_amount' => 2000, 'recurring' => ['interval' => 'month'],
        ], $this->acme)->assertOk()->json('id');

        $subscription = $this->postJson('/v1/subscriptions', [
            'customer' => $customer,
            'items' => [['price' => $price]],
            'coupon' => 'LAUNCH10',
            'collection_method' => 'charge_automatically',
            'payment_behavior' => 'default_incomplete',
        ], $this->acme)->assertOk()->assertJsonPath('status', 'incomplete');

        return ['customer' => $customer, 'price' => $price, 'subscription' => $subscription->json('id'), 'invoice' => $subscription->json('latest_invoice')];
    }

    private function activate(array $ids): void
    {
        $this->postJson("/v1/invoices/{$ids['invoice']}/pay", ['payment_reference' => 'ch_first'], $this->acme)
            ->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('amount_paid', 1800);
        $this->assertSame('active', $this->subStatus($ids['subscription']));
    }

    private function at(string $offset): void
    {
        $this->travelTo($this->start->modify($offset));
        $this->artisan('billing:advance')->assertSuccessful();
    }

    private function renewalInvoice(string $subscription): array
    {
        $invoices = $this->getJson("/v1/invoices?subscription={$subscription}&limit=10", $this->acme)->assertOk()->json('data');
        $renewal = array_values(array_filter($invoices, fn (array $i) => $i['billing_reason'] === 'subscription_cycle'));
        $this->assertCount(1, $renewal);

        return $renewal[0];
    }

    /** @return list<array> delivered event bodies of a type for the object */
    private function delivered(string $type, string $objectId): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => json_decode($pair[0]->body(), true))
            ->filter(fn (array $body) => $body['type'] === $type && ($body['data']['object']['id'] ?? null) === $objectId)
            ->values()->all();
    }

    /** @return list<array> payment_request payloads in delivery order */
    private function requests(string $invoiceId): array
    {
        return array_map(fn (array $body) => $body['data']['object']['payment_request'], $this->delivered('invoice.payment_requested', $invoiceId));
    }

    private function subStatus(string $subscription): string
    {
        return $this->getJson("/v1/subscriptions/{$subscription}", $this->acme)->assertOk()->json('status');
    }

    public function test_renewal_goes_from_payment_requests_to_past_due_and_recovers_on_payment(): void
    {
        $ids = $this->onboard(['renewal_grace_hours' => 24, 'payment_request_interval_hours' => 6]);
        $globexEndpoint = $this->postJson('/v1/webhook_endpoints', ['url' => 'https://hooks.globex.example/x', 'enabled_events' => ['*']], $this->globex)
            ->assertOk()->json('id');
        $this->postJson('/v1/webhook_endpoints', ['url' => 'https://live.acme.example/billing', 'enabled_events' => ['*']], $this->acmeLive)->assertOk();
        $this->activate($ids);

        $this->getJson("/v1/subscriptions/{$ids['subscription']}", $this->acme)
            ->assertJsonPath('current_period_end', $this->start->addMonth()->getTimestamp());

        $this->at('+1 month');
        $renewal = $this->renewalInvoice($ids['subscription']);
        $this->assertSame('open', $renewal['status']);
        $this->assertSame(1800, $renewal['amount_due']);
        $this->assertSame('active', $this->subStatus($ids['subscription']));

        $requests = $this->requests($renewal['id']);
        $this->assertSame([1], array_column($requests, 'attempt'));
        $this->assertSame($this->start->addMonth()->addHours(6)->getTimestamp(), $requests[0]['next_request_at']);

        $this->at('+1 month +6 hours');
        $this->at('+1 month +12 hours');
        $this->assertSame('active', $this->subStatus($ids['subscription']));
        $this->assertSame([1, 2, 3], array_column($this->requests($renewal['id']), 'attempt'));

        $this->at('+1 month +25 hours');
        $this->assertSame('past_due', $this->subStatus($ids['subscription']));
        $this->assertCount(1, $this->delivered('invoice.overdue', $renewal['id']));
        $this->assertNotEmpty($this->delivered('customer.subscription.updated', $ids['subscription']));

        $this->postJson("/v1/invoices/{$renewal['id']}/pay", ['payment_reference' => 'ch_renewal'], $this->acme)
            ->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame('active', $this->subStatus($ids['subscription']));
        $this->assertCount(1, $this->delivered('invoice.paid', $renewal['id']));

        $this->assertDeliveriesAreSignedAndIsolated($globexEndpoint);
        $this->assertOtherAccountSeesNothing($ids, $renewal['id']);
    }

    public function test_unpaid_renewal_is_canceled_after_dunning_max_days(): void
    {
        $ids = $this->onboard(['renewal_grace_hours' => 24, 'dunning_retry_days' => [1, 3], 'dunning_max_days' => 5, 'final_action' => 'cancel']);
        $this->activate($ids);

        $this->at('+1 month');
        $renewal = $this->renewalInvoice($ids['subscription']);

        $this->at('+1 month +25 hours');
        $this->assertSame('past_due', $this->subStatus($ids['subscription']));

        $this->at('+1 month +24 hours +5 days -1 hour');
        $this->assertSame('past_due', $this->subStatus($ids['subscription']));

        $this->at('+1 month +24 hours +5 days +1 hour');
        $this->assertSame('canceled', $this->subStatus($ids['subscription']));
        $this->assertCount(1, $this->delivered('customer.subscription.deleted', $ids['subscription']));
        $this->assertContains('dunning', array_column($this->requests($renewal['id']), 'phase'));
    }

    private function assertDeliveriesAreSignedAndIsolated(string $globexEndpoint): void
    {
        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]);
        $this->assertNotEmpty($sent);

        foreach ($sent as $request) {
            $this->assertSame(self::URL, $request->url());
            $header = $request->header('Billing-Signature')[0];
            preg_match('/t=(\d+)/', $header, $t);
            $this->assertTrue(app(WebhookSigner::class)->verify($header, $request->body(), $this->secret, now: (int) $t[1]));
            $this->assertFalse(json_decode($request->body(), true)['livemode']);
        }

        $this->getJson("/v1/webhook_endpoints/{$globexEndpoint}/deliveries", $this->globex)->assertOk()->assertJsonPath('data', []);
    }

    private function assertOtherAccountSeesNothing(array $ids, string $renewalInvoice): void
    {
        foreach ([
            "customers/{$ids['customer']}", "prices/{$ids['price']}", "subscriptions/{$ids['subscription']}",
            "invoices/{$ids['invoice']}", "invoices/{$renewalInvoice}", 'coupons/LAUNCH10',
        ] as $path) {
            $this->getJson("/v1/{$path}", $this->globex)->assertNotFound();
        }

        $this->postJson("/v1/invoices/{$renewalInvoice}/pay", [], $this->globex)->assertNotFound();

        foreach (['customers', 'subscriptions', 'invoices'] as $list) {
            $this->getJson("/v1/{$list}", $this->globex)->assertOk()->assertJsonPath('data', []);
        }

        $this->getJson('/v1/events', $this->globex)->assertOk()->assertJsonPath('data', []);
    }
}
