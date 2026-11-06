<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BadMethodCallException;
use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Tests\Support\FakeTransport;
use BillingPlatform\Sdk\Transport\HttpResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    private function client(FakeTransport $transport, array $options = []): BillingClient
    {
        return new BillingClient('sk_test_abc', 'https://billing.test/', ['transport' => $transport, 'sleeper' => fn () => null] + $options);
    }

    public function test_request_carries_auth_headers_and_a_form_encoded_body(): void
    {
        $http = new FakeTransport(FakeTransport::json(['id' => 'cus_1', 'object' => 'customer']));

        $customer = $this->client($http, ['apiVersion' => '2026-10-30'])->customers->create([
            'email' => 'jenny@example.com',
            'address' => ['city' => 'Berlin'],
            'metadata' => ['vip' => true, 'note' => null],
            'tax_exempt' => false,
            'description' => '',
        ]);

        $request = $http->last();
        $this->assertSame('POST', $request->method);
        $this->assertSame('https://billing.test/v1/customers', $request->url);
        $this->assertSame('Bearer sk_test_abc', $request->header('Authorization'));
        $this->assertSame('2026-10-30', $request->header('Billing-Version'));
        $this->assertSame('application/x-www-form-urlencoded', $request->header('Content-Type'));
        $this->assertStringStartsWith('BillingPlatform-PHP/', $request->header('User-Agent'));

        parse_str($request->body, $sent);
        $this->assertSame([
            'email' => 'jenny@example.com',
            'address' => ['city' => 'Berlin'],
            'metadata' => ['vip' => 'true', 'note' => ''],
            'tax_exempt' => 'false',
            'description' => '',
        ], $sent);
        $this->assertSame('cus_1', $customer->id);
    }

    public function test_get_params_go_in_the_query_string_with_expand_and_list_indexes(): void
    {
        $http = new FakeTransport(FakeTransport::json(['id' => 'sub_1', 'object' => 'subscription']));

        $this->client($http)->subscriptions->retrieve('sub 1/x', ['expand' => ['latest_invoice', 'customer'], 'created' => ['gte' => 5]]);

        $request = $http->last();
        $this->assertNull($request->body);
        $this->assertNull($request->header('Idempotency-Key'));
        $this->assertSame('/v1/subscriptions/sub%201%2Fx', parse_url($request->url, PHP_URL_PATH));
        parse_str(parse_url($request->url, PHP_URL_QUERY), $query);
        $this->assertSame(['expand' => ['latest_invoice', 'customer'], 'created' => ['gte' => '5']], $query);
    }

    public function test_writes_get_an_auto_idempotency_key_unless_disabled_or_overridden(): void
    {
        $answer = FakeTransport::json(['object' => 'customer', 'id' => 'cus_1']);
        $http = new FakeTransport($answer, $answer, $answer, $answer);
        $client = $this->client($http);

        $client->customers->create([]);
        $client->customers->delete('cus_1');
        $client->customers->create([], ['idempotency_key' => 'order-42']);
        $this->client($http, ['autoIdempotency' => false])->customers->create([]);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $http->requests[0]->header('Idempotency-Key'));
        $this->assertNotNull($http->requests[1]->header('Idempotency-Key'));
        $this->assertNotSame($http->requests[0]->header('Idempotency-Key'), $http->requests[1]->header('Idempotency-Key'));
        $this->assertSame('order-42', $http->requests[2]->header('Idempotency-Key'));
        $this->assertNull($http->requests[3]->header('Idempotency-Key'));
    }

    public function test_per_request_options_override_client_defaults(): void
    {
        $http = new FakeTransport(FakeTransport::json(['object' => 'customer', 'id' => 'cus_1']));

        $this->client($http, ['timeout' => 30])->customers->retrieve('cus_1', [], [
            'api_key' => 'rk_test_other', 'timeout' => 5, 'headers' => ['X-Trace' => 't1'],
        ]);

        $this->assertSame('Bearer rk_test_other', $http->last()->header('Authorization'));
        $this->assertSame(5.0, $http->last()->timeout);
        $this->assertSame('t1', $http->last()->header('X-Trace'));
    }

    public function test_unknown_request_options_are_rejected_instead_of_ignored(): void
    {
        $http = new FakeTransport;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('idempotencyKey');
        $this->client($http)->customers->create([], ['idempotencyKey' => 'order-1']);
    }

    public function test_stripe_php_method_names_are_aliases(): void
    {
        $answer = FakeTransport::json(['object' => 'invoice', 'id' => 'in_1']);
        $http = new FakeTransport($answer, $answer, $answer, $answer);
        $client = $this->client($http);

        $client->invoices->finalizeInvoice('in_1');
        $client->invoices->sendInvoice('in_1');
        $client->invoices->voidInvoice('in_1');
        $client->creditNotes->voidCreditNote('cn_1');

        $this->assertSame(
            ['/v1/invoices/in_1/finalize', '/v1/invoices/in_1/send', '/v1/invoices/in_1/void', '/v1/credit_notes/cn_1/void'],
            array_map(fn ($r) => parse_url($r->url, PHP_URL_PATH), $http->requests),
        );
    }

    public function test_objects_support_property_array_and_nested_access(): void
    {
        $http = new FakeTransport(FakeTransport::json([
            'id' => 'sub_1', 'object' => 'subscription', 'metadata' => ['a' => '1'], 'latest_invoice' => ['id' => 'in_1', 'object' => 'invoice'],
            'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item']], 'has_more' => false, 'url' => '/v1/subscription_items?subscription=sub_1'],
        ], headers: ['Request-Id' => 'req_1']));

        $sub = $this->client($http)->subscriptions->retrieve('sub_1');

        $this->assertSame('sub_1', $sub['id']);
        $this->assertSame('1', $sub->metadata['a']);
        $this->assertInstanceOf(BillingObject::class, $sub->latest_invoice);
        $this->assertSame('in_1', $sub->latest_invoice->id);
        $this->assertInstanceOf(ListObject::class, $sub->items);
        $this->assertSame('si_1', $sub->items->data()[0]->id);
        $this->assertTrue(isset($sub->items) && ! isset($sub->missing));
        $this->assertNull($sub->missing);
        $this->assertSame('req_1', $sub->getLastResponse()->requestId());
        $this->assertSame('in_1', $sub->toArray()['latest_invoice']['id']);
        $this->assertSame('sub_1', json_decode((string) $sub, true)['id']);
    }

    public function test_empty_json_objects_stay_objects_and_empty_lists_stay_lists(): void
    {
        $http = new FakeTransport(new HttpResponse(200, [], '{"id":"cus_1","object":"customer","metadata":{},"address":{"line1":null},"tax_ids":[],"invoice_settings":{"custom_fields":[]}}'));

        $customer = $this->client($http)->customers->retrieve('cus_1');

        $this->assertInstanceOf(BillingObject::class, $customer->metadata);
        $this->assertCount(0, $customer->metadata);
        $this->assertNull($customer->metadata->crm);
        $this->assertSame([], $customer->tax_ids);
        $this->assertSame(['line1' => null], $customer->address->toArray());
        $this->assertSame(
            '{"id":"cus_1","object":"customer","metadata":{},"address":{"line1":null},"tax_ids":[],"invoice_settings":{"custom_fields":[]}}',
            $customer->toJson(JSON_UNESCAPED_SLASHES),
        );
    }

    public function test_objects_are_read_only(): void
    {
        $object = BillingObject::constructFrom(['id' => 'x', 'object' => 'thing']);

        $this->expectException(BadMethodCallException::class);
        $object['id'] = 'y';
    }

    public function test_enum_dates_and_unsupported_values_are_encoded_or_rejected(): void
    {
        $http = new FakeTransport(FakeTransport::json(['object' => 'x']));
        $client = $this->client($http);

        $client->invoices->create(['due_date' => new \DateTimeImmutable('@1767225600'), 'percent' => 12.5]);
        parse_str($http->last()->body, $sent);
        $this->assertSame(['due_date' => '1767225600', 'percent' => '12.5'], $sent);

        $this->expectException(InvalidArgumentException::class);
        $client->invoices->create(['bad' => new \stdClass]);
    }

    public function test_constructor_and_ids_are_validated(): void
    {
        $client = $this->client(new FakeTransport);

        try {
            $client->customers->retrieve('');
            $this->fail('empty id accepted');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        foreach ([
            fn () => new BillingClient('', 'https://x.test'),
            fn () => new BillingClient('sk_test_a', 'ftp://x.test'),
            fn () => new BillingClient('sk_test_a', 'https://x.test', ['retries' => 3]),
        ] as $bad) {
            try {
                $bad();
                $this->fail('invalid constructor input accepted');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame('https://x.test', (new BillingClient('sk_test_a', 'https://x.test/v1/', ['transport' => new FakeTransport]))->getBaseUrl());
    }
}
