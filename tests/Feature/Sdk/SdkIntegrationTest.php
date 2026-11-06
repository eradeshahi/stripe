<?php

namespace Tests\Feature\Sdk;

use App\Billing\Support\DnsResolver;
use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Exception\AuthenticationException;
use BillingPlatform\Sdk\Exception\IdempotencyException;
use BillingPlatform\Sdk\Exception\InvalidRequestException;
use BillingPlatform\Sdk\Exception\NotFoundException;
use BillingPlatform\Sdk\Exception\PermissionException;
use BillingPlatform\Sdk\Exception\SignatureVerificationException;
use BillingPlatform\Sdk\Webhook;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The PHP SDK against the real application: HTTP kernel in-process, signed webhooks captured at the HTTP client. */
class SdkIntegrationTest extends TestCase
{
    private const HOOK_URL = 'https://hooks.example.com/billing';

    private BillingClient $billing;

    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__.'/../../../sdk/php/autoload.php';
        require_once __DIR__.'/KernelTransport.php';

        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(['hooks.example.com/*' => Http::response('ok')]);

        $this->billing = $this->clientFor($this->apiHeaders());
    }

    /** @param  array<string, string>  $headers */
    private function clientFor(array $headers): BillingClient
    {
        return new BillingClient(substr($headers['Authorization'], 7), 'http://localhost', [
            'transport' => new KernelTransport($this),
            'maxRetries' => 0,
        ]);
    }

    /** @return list<Request> webhook deliveries of one event type, oldest first */
    private function deliveries(string $type): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => json_decode($request->body(), true)['type'] === $type)
            ->values()->all();
    }

    public function test_customer_to_paid_subscription_to_verified_webhook(): void
    {
        $endpoint = $this->billing->webhookEndpoints->create(['url' => self::HOOK_URL, 'enabled_events' => ['invoice.*', 'customer.*']]);
        $secret = $endpoint->secret;
        $this->assertStringStartsWith('whsec_', $secret);

        $customer = $this->billing->customers->create(['email' => 'jenny@example.com', 'name' => 'Jenny Rosen', 'metadata' => ['crm' => '42']]);
        $product = $this->billing->products->create(['name' => 'Pro plan']);
        $price = $this->billing->prices->create([
            'product' => $product->id, 'currency' => 'usd', 'unit_amount' => 2900, 'recurring' => ['interval' => 'month'],
        ]);

        $subscription = $this->billing->subscriptions->create([
            'customer' => $customer->id,
            'items' => [['price' => $price->id, 'quantity' => 1]],
            'collection_method' => 'charge_automatically',
            'payment_behavior' => 'default_incomplete',
            'expand' => ['latest_invoice'],
        ]);
        $this->assertSame('incomplete', $subscription->status);
        $this->assertInstanceOf(BillingObject::class, $subscription->latest_invoice);
        $invoice = $subscription->latest_invoice;
        $this->assertSame(2900, $invoice->amount_due);

        // The platform asks the merchant to charge: a signed invoice.payment_requested webhook.
        $requested = $this->deliveries('invoice.payment_requested');
        $this->assertCount(1, $requested);
        $event = Webhook::constructEvent($requested[0]->body(), $requested[0]->header('Billing-Signature')[0], $secret);
        $this->assertSame($invoice->id, $event->data->object->id);
        $this->assertSame(1, $event->data->object->payment_request->attempt);

        // The merchant reports the charge.
        $paid = $this->billing->invoices->pay($invoice->id, ['payment_reference' => 'ch_sdk_1']);
        $this->assertSame('paid', $paid->status);
        $this->assertSame('active', $this->billing->subscriptions->retrieve($subscription->id)->status);

        // Events are listable and auto-paginate (limit 2 forces several pages).
        $events = $this->billing->events->all(['limit' => 2, 'type' => 'invoice.*']);
        $types = [];
        foreach ($events->autoPagingIterator() as $item) {
            $types[$item->id] = $item->type;
        }
        $this->assertTrue($events->hasMore());
        $this->assertContains('invoice.paid', $types);
        $this->assertContains('invoice.payment_requested', $types);

        // The invoice.paid delivery verifies with the endpoint secret, and nothing else verifies.
        $delivery = $this->deliveries('invoice.paid')[0];
        $body = $delivery->body();
        $header = $delivery->header('Billing-Signature')[0];
        $signed = Webhook::constructEvent($body, $header, $secret);
        $this->assertSame('invoice.paid', $signed->type);
        $this->assertArrayHasKey($signed->id, $types);
        $this->assertSame($invoice->id, $signed->data->object->id);
        $this->assertSame($signed->id, $this->billing->events->retrieve($signed->id)->id);

        foreach ([[$body.' ', $header, $secret], [$body, $header, 'whsec_wrong']] as [$payload, $sig, $key]) {
            try {
                Webhook::constructEvent($payload, $sig, $key);
                $this->fail('a forged webhook was accepted');
            } catch (SignatureVerificationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_a_rotated_secret_still_verifies_with_either_secret(): void
    {
        $endpoint = $this->billing->webhookEndpoints->create(['url' => self::HOOK_URL, 'enabled_events' => ['customer.created']]);
        $rotated = $this->billing->webhookEndpoints->rotateSecret($endpoint->id);
        $this->assertNotSame($endpoint->secret, $rotated->secret);

        $this->billing->customers->create(['email' => 'rot@example.com']);

        $delivery = $this->deliveries('customer.created')[0];
        $this->assertSame(2, substr_count($delivery->header('Billing-Signature')[0], 'v1='));

        foreach ([$endpoint->secret, $rotated->secret] as $secret) {
            $this->assertSame('customer.created', Webhook::constructEvent($delivery->body(), $delivery->header('Billing-Signature')[0], $secret)->type);
        }
    }

    public function test_api_errors_become_typed_exceptions(): void
    {
        try {
            $this->billing->customers->retrieve('cus_missing');
            $this->fail('not found was not raised');
        } catch (NotFoundException $e) {
            $this->assertSame('resource_missing', $e->getErrorCode());
            $this->assertStringStartsWith('req_', $e->getRequestId());
        }

        try {
            $this->billing->customers->create(['bogus_field' => 'x']);
            $this->fail('invalid request was not raised');
        } catch (InvalidRequestException $e) {
            $this->assertSame('parameter_unknown', $e->getErrorCode());
            $this->assertSame('bogus_field', $e->getParam());
        }

        $this->expectException(AuthenticationException::class);
        (new BillingClient('sk_test_nope', 'http://localhost', ['transport' => new KernelTransport($this)]))->customers->all();
    }

    public function test_restricted_keys_and_idempotency_work_through_the_sdk(): void
    {
        $readOnly = $this->clientFor($this->restrictedHeaders(['customers' => 'read']));
        $this->assertCount(0, $readOnly->customers->all());

        try {
            $readOnly->customers->create(['email' => 'x@example.com']);
            $this->fail('permission was not enforced');
        } catch (PermissionException $e) {
            $this->assertSame(403, $e->getHttpStatus());
        }

        $first = $this->billing->customers->create(['email' => 'same@example.com'], ['idempotency_key' => 'sdk-key-1']);
        $replay = $this->billing->customers->create(['email' => 'same@example.com'], ['idempotency_key' => 'sdk-key-1']);
        $this->assertSame($first->id, $replay->id);
        $this->assertSame('true', $replay->getLastResponse()->header('idempotent-replayed'));

        $this->expectException(IdempotencyException::class);
        $this->billing->customers->create(['email' => 'different@example.com'], ['idempotency_key' => 'sdk-key-1']);
    }

    public function test_form_encoded_booleans_nulls_and_nested_lists_reach_the_api_as_meant(): void
    {
        $customer = $this->billing->customers->create(['email' => 'form@example.com', 'metadata' => ['a' => '1', 'b' => '2']]);
        $this->assertSame(['b' => '2'], $this->billing->customers->update($customer->id, ['metadata' => ['a' => null]])->metadata->toArray());
        $cleared = $this->billing->customers->update($customer->id, ['metadata' => null]);
        $this->assertInstanceOf(BillingObject::class, $cleared->metadata);
        $this->assertCount(0, $cleared->metadata);
        $this->assertSame('{}', json_encode($cleared->metadata));

        $product = $this->billing->products->create(['name' => 'Seats']);
        $this->assertFalse($this->billing->products->update($product->id, ['active' => false])->active);
        $this->assertTrue($this->billing->products->update($product->id, ['active' => true])->active);
        $prices = array_map(fn (int $amount) => $this->billing->prices->create([
            'product' => $product->id, 'currency' => 'usd', 'unit_amount' => $amount, 'recurring' => ['interval' => 'month'],
        ])->id, [1000, 250]);

        $subscription = $this->billing->subscriptions->create([
            'customer' => $customer->id, 'collection_method' => 'send_invoice', 'days_until_due' => 30,
            'items' => [['price' => $prices[0], 'quantity' => 2], ['price' => $prices[1], 'quantity' => 3]],
        ]);
        $this->assertTrue($this->billing->subscriptions->update($subscription->id, ['cancel_at_period_end' => true])->cancel_at_period_end);

        // Two lines, one per page.
        $lines = $this->billing->invoices->allLines($subscription->latest_invoice, ['limit' => 1]);
        $amounts = array_map(fn ($line) => $line->amount, iterator_to_array($lines->autoPagingIterator(), false));
        sort($amounts);
        $this->assertSame([750, 2000], $amounts);

        $item = $this->billing->invoiceItems->create(['customer' => $customer->id, 'amount' => 500, 'currency' => 'usd', 'discountable' => false]);
        $this->assertFalse($item->discountable);
        $this->assertSame([$item->id], array_map(fn ($i) => $i->id, $this->billing->invoiceItems->all(['pending' => true])->data()));

        $canceled = $this->billing->subscriptions->cancel($subscription->id, ['invoice_now' => false, 'prorate' => false]);
        $this->assertSame('canceled', $canceled->status);
    }

    public function test_deletes_nested_params_and_search_round_trip(): void
    {
        $customer = $this->billing->customers->create(['email' => 'find@example.com', 'address' => ['city' => 'Berlin', 'country' => 'DE']]);
        $this->assertSame('Berlin', $customer->address->city);

        $found = $this->billing->customers->search(['query' => "email:'find@example.com'"]);
        $this->assertSame([$customer->id], array_map(fn ($c) => $c->id, iterator_to_array($found)));

        $deleted = $this->billing->customers->delete($customer->id);
        $this->assertTrue($deleted->deleted);
    }
}
