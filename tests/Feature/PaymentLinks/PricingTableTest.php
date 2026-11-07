<?php

namespace Tests\Feature\PaymentLinks;

use App\Billing\Services\PricingTableService;
use App\Models\CheckoutSession;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\PricingTable;
use App\Models\Product;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

class PricingTableTest extends TestCase
{
    /** @var array<string, array{product: Product, month: Price, year: Price}> */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    /** @return array{product: Product, month: Price, year: Price} */
    private function plan(string $name, int $monthly): array
    {
        $product = $this->makeProduct(['name' => $name, 'description' => "{$name} for everyone"]);

        return $this->plans[$name] = [
            'product' => $product,
            'month' => $this->makePrice(['product' => $product, 'unit_amount' => $monthly]),
            'year' => $this->makePrice(['product' => $product, 'unit_amount' => $monthly * 10, 'recurring_interval' => 'year']),
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function makeTable(array $overrides = []): PricingTable
    {
        $basic = $this->plan('Basic', 1000);
        $pro = $this->plan('Pro', 3000);

        return app(PricingTableService::class)->create($overrides + [
            'name' => 'Plans',
            'allow_promotion_codes' => true,
            'allowed_origins' => ['https://shop.example.com'],
            'columns' => [
                ['product' => $basic['product']->id, 'prices' => [$basic['month']->id, $basic['year']->id], 'features' => ['3 projects', '<b>Email</b> support']],
                ['product' => $pro['product']->id, 'prices' => [$pro['month']->id, $pro['year']->id], 'highlighted' => true, 'button_text' => 'Get Pro', 'features' => ['Unlimited projects']],
            ],
        ]);
    }

    public function test_table_creates_one_link_per_price_and_renders_prices_and_links(): void
    {
        $table = $this->makeTable();

        $links = PaymentLink::query()->get();
        $this->assertCount(4, $links);
        $this->assertSame([$table->id], $links->map(fn ($l) => $l->metadata['pricing_table'])->unique()->values()->all());
        $this->assertTrue($links->every(fn ($l) => $l->allow_promotion_codes && $l->active));

        $page = $this->get($table->url())->assertOk()
            ->assertSee('Basic')->assertSee('Pro for everyone')->assertSee('Monthly')->assertSee('Yearly')
            ->assertSee('10.00 USD')->assertSee('100.00 USD')->assertSee('30.00 USD')->assertSee('300.00 USD')
            ->assertSee('per month')->assertSee('per year')
            ->assertSee('3 projects')->assertSee('&lt;b&gt;Email&lt;/b&gt; support', false)->assertDontSee('<b>Email</b>', false)
            ->assertSee('Get Pro')->assertSee('Subscribe')->assertSee('Most popular');
        foreach ($links as $link) {
            $page->assertSee('href="'.$link->url().'"', false);
        }
        $page->assertSee('target="_top"', false);

        // A button leads through the payment link to a checkout session of that price.
        $link = PaymentLink::query()->findOrFail($table->columns[1]['prices'][0]['payment_link_id']);
        $this->get($link->url())->assertRedirect();
        $this->assertSame($link->id, CheckoutSession::query()->sole()->payment_link_id);
    }

    public function test_editing_and_deleting_keeps_links_in_sync(): void
    {
        $table = $this->makeTable();
        $basic = $this->plans['Basic'];
        $yearlyLink = PaymentLink::query()->findOrFail($table->columns[0]['prices'][1]['payment_link_id']);
        $monthlyLinkId = $table->columns[0]['prices'][0]['payment_link_id'];

        $input = fn (array $prices) => [
            'name' => 'Plans', 'columns' => [['product' => $basic['product']->id, 'prices' => $prices]],
        ];

        $table = app(PricingTableService::class)->update($table, $input([$basic['month']->id]));
        $this->assertSame($monthlyLinkId, $table->columns[0]['prices'][0]['payment_link_id']);
        $this->assertFalse($yearlyLink->fresh()->active);
        $this->assertSame(1, PaymentLink::query()->where('active', true)->count());
        $this->assertSame(3, PaymentLink::query()->where('active', false)->count());
        $this->get($yearlyLink->url())->assertStatus(410);
        $this->get($table->url())->assertOk()->assertDontSee('Yearly')->assertDontSee('Pro for everyone');

        $table = app(PricingTableService::class)->update($table, $input([$basic['month']->id, $basic['year']->id]));
        $this->assertNotSame($yearlyLink->id, $table->columns[0]['prices'][1]['payment_link_id']);
        $this->assertFalse($yearlyLink->fresh()->active);
        $this->get($table->url())->assertOk()->assertSee('Yearly');

        // An inactive table also closes its links; turning it back on reopens them, and new links follow the table.
        $table = app(PricingTableService::class)->update($table, ['active' => false] + $input([$basic['month']->id]));
        $this->get($table->url())->assertStatus(410)->assertSee('no longer available');
        $this->assertSame(0, PaymentLink::query()->where('active', true)->count());
        $this->get(PaymentLink::query()->findOrFail($monthlyLinkId)->url())->assertStatus(410);

        $table = app(PricingTableService::class)->update($table, ['allow_promotion_codes' => true] + $input([$basic['month']->id, $basic['year']->id]));
        $live = PaymentLink::query()->whereIn('id', $table->paymentLinkIds())->get();
        $this->assertTrue($live->every(fn ($l) => $l->active && $l->allow_promotion_codes));
        $this->assertSame(2, PaymentLink::query()->where('active', true)->count());

        app(PricingTableService::class)->delete($table->fresh());
        $this->assertSame(0, PaymentLink::query()->where('active', true)->count());
        $this->get($table->url())->assertNotFound();
    }

    public function test_per_price_button_text_and_trial_days_reach_the_page_and_the_links(): void
    {
        $basic = $this->plan('Basic', 1000);
        $input = fn (?int $trial) => ['name' => 'Plans', 'columns' => [[
            'product' => $basic['product']->id,
            'prices' => [['price' => $basic['month']->id, 'button_text' => 'Try monthly', 'trial_period_days' => $trial], $basic['year']->id],
        ]]];

        $table = app(PricingTableService::class)->create($input(14));
        $monthly = PaymentLink::query()->findOrFail($table->columns[0]['prices'][0]['payment_link_id']);
        $this->assertSame(14, $monthly->subscription_data['trial_period_days']);
        $this->assertNull(PaymentLink::query()->findOrFail($table->columns[0]['prices'][1]['payment_link_id'])->subscription_data);

        $this->get($table->url())->assertOk()->assertSee('Try monthly')->assertSee('14-day free trial')->assertSee('Subscribe');
        $this->getJson("/v1/pricing_tables/{$table->id}", $this->apiHeaders())
            ->assertJsonPath('columns.0.prices.0.button_text', 'Try monthly')->assertJsonPath('columns.0.prices.0.trial_period_days', 14)
            ->assertJsonPath('columns.0.prices.1.trial_period_days', null);

        $this->get($monthly->url())->assertRedirect();
        $this->assertSame(14, CheckoutSession::query()->sole()->subscription_data['trial_period_days']);

        // The same link is kept and loses its trial with the entry.
        $table = app(PricingTableService::class)->update($table, $input(null));
        $this->assertSame($monthly->id, $table->columns[0]['prices'][0]['payment_link_id']);
        $this->assertNull($monthly->fresh()->subscription_data);

        $this->expectException(ValidationException::class);
        app(PricingTableService::class)->update($table, $input(731));
    }

    public function test_custom_colors_are_validated_and_rendered_as_css_variables(): void
    {
        $table = $this->makeTable(['appearance' => ['primary_color' => '#FFCC00', 'background_color' => '#111111']]);
        $this->assertSame(['primary_color' => '#ffcc00', 'background_color' => '#111111'], $table->appearance);

        $this->get($table->url())->assertOk()
            ->assertSee('--accent: #ffcc00; --accent-text: #111827;', false)->assertSee('--bg: #111111;', false)->assertSee('--text: #f3f4f6;', false);
        $this->getJson("/v1/pricing_tables/{$table->id}", $this->apiHeaders())->assertJsonPath('appearance.primary_color', '#ffcc00');

        foreach (['red', '#fff', '#ff0000; } body { display: none', '#ff0000</style><script>', 'url(x)'] as $color) {
            try {
                $this->makeTable(['name' => 'Bad', 'appearance' => ['primary_color' => $color]]);
                $this->fail("Accepted color {$color}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('appearance.primary_color', $e->errors());
            }
        }

        // A stored value that is not a hex color never reaches the page.
        $table->forceFill(['appearance' => ['primary_color' => '#000000;}*{display:none']])->save();
        $this->get($table->url())->assertOk()->assertDontSee('display:none', false)->assertDontSee('#000000', false);
    }

    public function test_frame_ancestors_are_only_open_on_the_pricing_table_page(): void
    {
        $table = $this->makeTable(['allowed_origins' => ['https://shop.example.com', 'https://*.example.org', 'http://localhost:3000']]);

        $response = $this->get($table->url())->assertOk()->assertCookieMissing(config('session.cookie'))->assertCookieMissing('XSRF-TOKEN');
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'self' https://shop.example.com https://*.example.org http://localhost:3000", $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("script-src 'nonce-", $csp);
        $this->assertFalse($response->headers->has('X-Frame-Options'));

        $closed = $this->makeTable(['name' => 'Closed', 'allowed_origins' => []]);
        $this->assertStringEndsWith("frame-ancestors 'self'", $this->get($closed->url())->assertOk()->headers->get('Content-Security-Policy'));

        // Every other hosted page stays unframeable.
        $link = PaymentLink::query()->findOrFail($table->columns[0]['prices'][0]['payment_link_id']);
        $checkout = $this->get($link->url())->assertRedirect()->headers->get('Location');
        foreach ([$link->url(), $link->url().'/confirmation', $checkout] as $url) {
            $this->get($url)->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")->assertHeader('X-Frame-Options', 'DENY');
        }
    }

    public function test_allowed_origins_are_validated_to_prevent_header_injection(): void
    {
        foreach (['https://a.com; script-src *', 'http://evil.com', 'https://a.com/path', '*', 'javascript:alert(1)', "https://a.com\r\nX: y", 'https://a.com *', "'none'",
            'http://localhost.evil.com', 'http://127.0.0.1.evil.com', 'https://*.com', 'https://*', 'https://com'] as $origin) {
            try {
                $this->makeTable(['allowed_origins' => [$origin]]);
                $this->fail("Accepted origin {$origin}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('allowed_origins.0', $e->errors());
            }
        }

        $this->assertSame(0, PricingTable::query()->count());
        $this->assertSame(0, PaymentLink::query()->count());

        $table = $this->makeTable(['allowed_origins' => [' https://Shop.Example.com/ ', 'https://shop.example.com', 'https://localhost:8443']]);
        $this->assertSame(['https://shop.example.com', 'https://localhost:8443'], $table->allowed_origins);
    }

    public function test_column_rules(): void
    {
        $basic = $this->plan('Basic', 1000);
        $pro = $this->plan('Pro', 3000);
        $oneTime = $this->makePrice(['product' => $basic['product'], 'type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null]);
        $second = $this->makePrice(['product' => $basic['product'], 'unit_amount' => 1500]);

        $attempt = fn (array $columns) => app(PricingTableService::class)->create(['name' => 'T', 'columns' => $columns]);
        $column = fn (Product $product, array $prices, array $extra = []) => ['product' => $product->id, 'prices' => $prices] + $extra;

        $rejected = [
            'one-time price' => [$column($basic['product'], [$oneTime->id])],
            'price of another product' => [$column($basic['product'], [$pro['month']->id])],
            'two prices per interval' => [$column($basic['product'], [$basic['month']->id, $second->id])],
            'two highlighted' => [$column($basic['product'], [$basic['month']->id], ['highlighted' => true]), $column($pro['product'], [$pro['month']->id], ['highlighted' => true])],
            'same product twice' => [$column($basic['product'], [$basic['month']->id]), $column($basic['product'], [$basic['year']->id])],
        ];

        foreach ($rejected as $why => $columns) {
            try {
                $attempt($columns);
                $this->fail("Accepted: {$why}");
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(AssertionFailedError::class, $e, $why);
            }
        }

        $products = collect(range(1, 5))->map(fn ($i) => $this->plan("P{$i}", 100 * $i));
        $this->expectException(ValidationException::class);
        $attempt($products->map(fn ($p) => $column($p['product'], [$p['month']->id]))->all());
    }

    public function test_api_retrieve_gives_embed_code_and_tokens_are_tenant_isolated(): void
    {
        $table = $this->makeTable();

        $this->getJson("/v1/pricing_tables/{$table->id}", $this->apiHeaders())->assertOk()
            ->assertJsonPath('object', 'pricing_table')
            ->assertJsonPath('url', $table->url())
            ->assertJsonPath('columns.1.highlighted', true)
            ->assertJsonPath('columns.0.prices.0.price', $this->plans['Basic']['month']->id)
            ->assertJsonPath('columns.0.prices.0.payment_link', $table->columns[0]['prices'][0]['payment_link_id'])
            ->assertJsonPath('embed_code', '<script async src="'.PaymentLink::publicUrl('/js/pricing-table.js').'" data-pricing-table-id="'.$table->id.'" data-public-token="'.$table->public_token.'"></script>');

        $other = $this->createAccount('Other Co');
        $this->getJson("/v1/pricing_tables/{$table->id}", $this->apiHeaders(false, $other))->assertNotFound();
        $this->getJson("/v1/pricing_tables/{$table->id}", $this->restrictedHeaders(['customers' => 'read']))->assertStatus(403);
        $this->postJson('/v1/pricing_tables', [], $this->apiHeaders())->assertStatus(404);

        $theirs = $this->inMode(false, function () {
            $product = $this->makeProduct(['name' => 'Rival plan']);
            $price = $this->makePrice(['product' => $product]);

            return app(PricingTableService::class)->create(['name' => 'Rival', 'columns' => [['product' => $product->id, 'prices' => [$price->id]]]]);
        }, $other);

        $this->get($table->url())->assertOk()->assertSee('Basic')->assertDontSee('Rival plan');
        $this->get($theirs->url())->assertOk()->assertSee('Rival plan')->assertDontSee('Basic')->assertDontSee('Pro for everyone');
        $this->get(PaymentLink::publicUrl('/pricing-table/'.$table->id))->assertNotFound();
        $this->get(PaymentLink::publicUrl('/pricing-table/'.str_repeat('z', 32)))->assertNotFound();

        $this->get($table->url())->assertSee('Test mode');
    }
}
