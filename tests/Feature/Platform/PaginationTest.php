<?php

namespace Tests\Feature\Platform;

use App\Billing\Support\Expand;
use Illuminate\Http\Request;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    public function test_cursor_pagination_walks_newest_first(): void
    {
        $ids = collect(range(1, 5))->map(fn ($i) => $this->makeCustomer(['name' => "C{$i}"])->id)->reverse()->values();
        $headers = $this->apiHeaders();

        $page1 = $this->getJson('/v1/customers?limit=2', $headers)->assertOk()
            ->assertJsonPath('object', 'list')
            ->assertJsonPath('url', '/v1/customers')
            ->assertJsonPath('has_more', true);
        $this->assertSame($ids->take(2)->all(), collect($page1->json('data'))->pluck('id')->all());

        $page2 = $this->getJson("/v1/customers?limit=2&starting_after={$ids[1]}", $headers)->assertOk()->assertJsonPath('has_more', true);
        $this->assertSame($ids->slice(2, 2)->values()->all(), collect($page2->json('data'))->pluck('id')->all());

        $page3 = $this->getJson("/v1/customers?limit=2&starting_after={$ids[3]}", $headers)->assertOk()->assertJsonPath('has_more', false);
        $this->assertSame([$ids[4]], collect($page3->json('data'))->pluck('id')->all());

        $back = $this->getJson("/v1/customers?limit=2&ending_before={$ids[4]}", $headers)->assertOk()->assertJsonPath('has_more', true);
        $this->assertSame([$ids[2], $ids[3]], collect($back->json('data'))->pluck('id')->all());
    }

    public function test_invalid_limit_and_cursor_combinations_are_rejected(): void
    {
        $headers = $this->apiHeaders();

        $this->getJson('/v1/customers?limit=101', $headers)->assertStatus(400)->assertJsonPath('error.param', 'limit');
        $this->getJson('/v1/customers?limit=0', $headers)->assertStatus(400);
        $this->getJson('/v1/customers?starting_after=a&ending_before=b', $headers)->assertStatus(400);
    }

    public function test_expand_only_accepts_documented_fields(): void
    {
        $request = Request::create('/v1/x', 'GET', ['expand' => ['data.customer']]);

        $this->assertSame(['customer'], Expand::parse($request, ['customer'], list: true));
        $this->assertTrue(Expand::has($request, 'customer'));
        $this->assertSame(['customer'], Expand::relations($request));

        $this->getJson('/v1/customers?expand[]=bogus', $this->apiHeaders())
            ->assertStatus(400)
            ->assertJsonPath('error.param', 'expand');
    }
}
