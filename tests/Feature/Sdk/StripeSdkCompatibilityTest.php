<?php

namespace Tests\Feature\Sdk;

use App\Billing\Support\DnsResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Stripe\ApiRequestor;
use Stripe\Customer;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Invoice;
use Stripe\StripeClient;
use Stripe\Subscription;
use Stripe\Webhook;
use Tests\TestCase;

/**
 * Stripe's own PHP library (stripe/stripe-php, dev dependency) pointed at this API: the claim "Stripe-shaped" is
 * tested with the client merchants already use, not only with our SDK. Requests go through the HTTP kernel in-process.
 */
class StripeSdkCompatibilityTest extends TestCase
{
    private StripeClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private readonly TestCase $test) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $server = [];

                foreach ($headers as $line) {
                    [$name, $value] = array_map('trim', explode(':', $line, 2));
                    $key = strtoupper(str_replace('-', '_', $name));
                    $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
                }

                $response = $this->test->call(strtoupper($method), parse_url($absUrl, PHP_URL_PATH), $params, [], [], $server);

                return [(string) $response->getContent(), $response->getStatusCode(), $response->headers->all()];
            }
        });

        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);

        $this->stripe = new StripeClient(['api_key' => substr($this->apiHeaders()['Authorization'], 7), 'api_base' => 'http://localhost']);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_the_official_stripe_library_runs_a_subscription_lifecycle(): void
    {
        $endpoint = $this->stripe->webhookEndpoints->create(['url' => 'https://hooks.example.com/stripe', 'enabled_events' => ['invoice.paid']]);

        $product = $this->stripe->products->create(['name' => 'Pro']);
        $price = $this->stripe->prices->create(['product' => $product->id, 'currency' => 'usd', 'unit_amount' => 2900, 'recurring' => ['interval' => 'month']]);
        $customer = $this->stripe->customers->create(['email' => 'jenny@example.com', 'metadata' => ['crm' => '42']]);
        $this->assertInstanceOf(Customer::class, $customer);
        $this->assertSame('42', $customer->metadata['crm']);

        $customer = $this->stripe->customers->update($customer->id, ['name' => 'Jenny Rosen']);
        $this->assertSame('Jenny Rosen', $customer->name);

        $subscription = $this->stripe->subscriptions->create([
            'customer' => $customer->id,
            'items' => [['price' => $price->id]],
            'payment_behavior' => 'default_incomplete',
            'expand' => ['latest_invoice'],
        ], ['idempotency_key' => 'create-sub-1']);
        $this->assertInstanceOf(Subscription::class, $subscription);
        $this->assertSame('incomplete', $subscription->status);
        $this->assertInstanceOf(Invoice::class, $subscription->latest_invoice);
        $this->assertSame(2900, $subscription->latest_invoice->amount_due);

        $again = $this->stripe->subscriptions->create(['customer' => $customer->id, 'items' => [['price' => $price->id]], 'payment_behavior' => 'default_incomplete', 'expand' => ['latest_invoice']], ['idempotency_key' => 'create-sub-1']);
        $this->assertSame($subscription->id, $again->id);

        $paid = $this->stripe->invoices->pay($subscription->latest_invoice->id, ['paid_out_of_band' => true]);
        $this->assertSame('paid', $paid->status);
        $this->assertSame('active', $this->stripe->subscriptions->retrieve($subscription->id)->status);

        $invoices = $this->stripe->invoices->all(['customer' => $customer->id, 'limit' => 1]);
        $this->assertSame([$paid->id], array_map(fn ($i) => $i->id, iterator_to_array($invoices->autoPagingIterator(), false)));

        // Stripe's webhook verifier accepts our signature header as is.
        $delivery = Http::recorded()->map(fn (array $pair) => $pair[0])
            ->first(fn (Request $r) => json_decode($r->body(), true)['type'] === 'invoice.paid');
        $event = Webhook::constructEvent($delivery->body(), $delivery->header('Billing-Signature')[0], $endpoint->secret);
        $this->assertSame($paid->id, $event->data->object->id);

        $canceled = $this->stripe->subscriptions->cancel($subscription->id);
        $this->assertSame('canceled', $canceled->status);
    }

    public function test_pagination_and_errors_map_to_the_stripe_library_types(): void
    {
        foreach (range(1, 5) as $n) {
            $this->stripe->customers->create(['email' => "c{$n}@example.com"]);
        }

        $page = $this->stripe->customers->all(['limit' => 2]);
        $this->assertTrue($page->has_more);
        $this->assertCount(5, iterator_to_array($page->autoPagingIterator(), false));

        try {
            $this->stripe->customers->retrieve('cus_missing');
            $this->fail('a missing customer was returned');
        } catch (InvalidRequestException $e) {
            $this->assertSame(404, $e->getHttpStatus());
            $this->assertSame('resource_missing', $e->getStripeCode());
        }

        try {
            $this->stripe->prices->create(['currency' => 'usd', 'unit_amount' => -1, 'product' => 'prod_missing']);
            $this->fail('an invalid price was accepted');
        } catch (InvalidRequestException $e) {
            $this->assertSame(400, $e->getHttpStatus());
            $this->assertNotNull($e->getStripeParam());
        }
    }
}
