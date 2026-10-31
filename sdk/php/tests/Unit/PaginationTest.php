<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\Tests\Support\FakeTransport;
use BillingPlatform\Sdk\Transport\HttpRequest;
use BillingPlatform\Sdk\Transport\HttpResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PaginationTest extends TestCase
{
    /** @param  list<string>  $ids */
    private static function page(array $ids, bool $more, string $url = '/v1/customers'): HttpResponse
    {
        return FakeTransport::json([
            'object' => 'list', 'url' => $url, 'has_more' => $more,
            'data' => array_map(fn ($id) => ['id' => $id, 'object' => 'customer'], $ids),
        ]);
    }

    /** @return array<string, mixed> */
    private static function query(HttpRequest $request): array
    {
        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_auto_paging_walks_every_page_with_starting_after_and_keeps_filters(): void
    {
        $http = new FakeTransport(self::page(['cus_3', 'cus_2'], true), self::page(['cus_1'], false));
        $client = new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]);

        $ids = [];
        foreach ($client->customers->all(['limit' => 2, 'email' => 'a@b.c'])->autoPagingIterator() as $customer) {
            $ids[] = $customer->id;
        }

        $this->assertSame(['cus_3', 'cus_2', 'cus_1'], $ids);
        $this->assertCount(2, $http->requests);
        $this->assertSame(['limit' => '2', 'email' => 'a@b.c'], self::query($http->requests[0]));
        $this->assertSame(['limit' => '2', 'email' => 'a@b.c', 'starting_after' => 'cus_2'], self::query($http->requests[1]));
    }

    public function test_a_single_page_is_iterable_and_countable_without_more_requests(): void
    {
        $http = new FakeTransport(self::page(['cus_2', 'cus_1'], false));
        $list = (new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]))->customers->all();

        $this->assertCount(2, $list);
        $this->assertSame(['cus_2', 'cus_1'], array_map(fn ($c) => $c->id, iterator_to_array($list)));
        $this->assertSame(['cus_2', 'cus_1'], array_map(fn ($c) => $c->id, iterator_to_array($list->autoPagingIterator(), false)));
        $this->assertCount(1, $http->requests);
    }

    public function test_search_results_page_with_next_page(): void
    {
        $search = fn (array $ids, ?string $next) => FakeTransport::json([
            'object' => 'search_result', 'has_more' => $next !== null, 'next_page' => $next,
            'data' => array_map(fn ($id) => ['id' => $id, 'object' => 'customer'], $ids),
        ]);
        $http = new FakeTransport($search(['cus_1'], 'tok_2'), $search(['cus_2'], null));
        $client = new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]);

        $ids = array_map(fn ($c) => $c->id, iterator_to_array($client->customers->search(['query' => 'name:"J"'])->autoPagingIterator(), false));

        $this->assertSame(['cus_1', 'cus_2'], $ids);
        $this->assertSame(['query' => 'name:"J"', 'page' => 'tok_2'], self::query($http->requests[1]));
        $this->assertSame('/v1/customers/search', parse_url($http->requests[1]->url, PHP_URL_PATH));
    }

    public function test_a_list_nested_in_an_object_pages_through_its_own_url(): void
    {
        $http = new FakeTransport(
            FakeTransport::json(['id' => 'sub_1', 'object' => 'subscription', 'items' => [
                'object' => 'list', 'url' => '/v1/subscription_items?subscription=sub_1', 'has_more' => true,
                'data' => [['id' => 'si_1', 'object' => 'subscription_item']],
            ]]),
            FakeTransport::json(['object' => 'list', 'url' => '/v1/subscription_items', 'has_more' => false, 'data' => [['id' => 'si_2', 'object' => 'subscription_item']]]),
        );
        $client = new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]);

        $ids = array_map(fn ($i) => $i->id, iterator_to_array($client->subscriptions->retrieve('sub_1')->items->autoPagingIterator(), false));

        $this->assertSame(['si_1', 'si_2'], $ids);
        $this->assertSame(['subscription' => 'sub_1', 'starting_after' => 'si_1'], self::query($http->requests[1]));
    }

    public function test_a_nested_list_reuses_the_api_key_of_the_call_but_not_its_idempotency_key(): void
    {
        $http = new FakeTransport(
            FakeTransport::json(['id' => 'sub_1', 'object' => 'subscription', 'items' => [
                'object' => 'list', 'url' => '/v1/subscription_items?subscription=sub_1', 'has_more' => true,
                'data' => [['id' => 'si_1', 'object' => 'subscription_item']],
            ]]),
            self::page([], false, '/v1/subscription_items'),
        );
        $client = new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]);

        $client->subscriptions->update('sub_1', [], ['api_key' => 'sk_test_other', 'idempotency_key' => 'k1'])->items->nextPage();

        $this->assertSame('Bearer sk_test_other', $http->requests[1]->header('Authorization'));
        $this->assertNull($http->requests[1]->header('Idempotency-Key'));
    }

    public function test_backward_paging_is_rejected_instead_of_looping(): void
    {
        $http = new FakeTransport(self::page(['cus_2'], true));
        $list = (new BillingClient('sk_test_a', 'https://x.test', ['transport' => $http]))->customers->all(['ending_before' => 'cus_9']);

        $this->expectException(InvalidArgumentException::class);
        iterator_to_array($list->autoPagingIterator());
    }
}
