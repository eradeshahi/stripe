<?php

namespace Tests\Feature\PricingTax;

use App\Billing\Services\BillingEngine;
use App\Billing\Services\PricingTableService;
use App\Models\CheckoutSession;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\PaymentLink;
use App\Models\Price;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Schedules, the portal, payment links and pricing tables bill through currency_options like subscriptions do. */
class MultiCurrencyEntryPointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['billing.payments.default' => 'fake']);
    }

    /** @param  array<string, array<string, mixed>>  $options */
    private function priced(int $usd, array $options = [], array $attributes = []): Price
    {
        return $this->makePrice($attributes + ['unit_amount' => $usd, 'currency_options' => $options ?: null]);
    }

    private function token(TestResponse $response): string
    {
        return basename(parse_url($response->headers->get('Location'), PHP_URL_PATH));
    }

    // Subscription schedules

    /** @param  list<array<string, mixed>>  $phases */
    private function schedule(Customer $customer, array $phases): TestResponse
    {
        return $this->postJson('/v1/subscription_schedules', [
            'customer' => $customer->id,
            'phases' => $phases,
            'default_settings' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 7]],
        ], $this->apiHeaders());
    }

    public function test_a_schedule_bills_every_phase_in_the_requested_currency(): void
    {
        $start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($start);
        $basic = $this->priced(1000, ['eur' => ['unit_amount' => 900]]);
        $pro = $this->priced(2500, ['eur' => ['unit_amount' => 2200]]);
        $customer = $this->makeCustomer();

        $response = $this->schedule($customer, [
            ['currency' => 'EUR', 'items' => [['price' => $basic->id]], 'iterations' => 1],
            ['items' => [['price' => $pro->id, 'quantity' => 2]], 'iterations' => 1],
        ])->assertOk()->assertJsonPath('phases.0.currency', 'eur')->assertJsonPath('phases.1.currency', 'eur');

        $schedule = SubscriptionSchedule::query()->findOrFail($response->json('id'));
        $subscription = Subscription::query()->findOrFail($schedule->subscription_id);
        $this->assertSame(['eur', 'eur', 'eur'], [$schedule->currency, $subscription->currency, $customer->refresh()->currency]);
        $this->assertSame(900, Invoice::query()->findOrFail($subscription->latest_invoice_id)->total);

        $this->travelTo($start->addMonth());
        app(BillingEngine::class)->run();

        $renewal = Invoice::query()->findOrFail($subscription->refresh()->latest_invoice_id);
        $this->assertSame(['eur', 4400], [$renewal->currency, $renewal->total]);
    }

    public function test_a_schedule_follows_the_customer_currency_and_rejects_another_one(): void
    {
        $price = $this->priced(1000, ['eur' => ['unit_amount' => 900]]);
        $customer = $this->makeCustomer(['currency' => 'eur']);

        $this->schedule($customer, [['items' => [['price' => $price->id]], 'iterations' => 1]])
            ->assertOk()->assertJsonPath('phases.0.currency', 'eur');
        $this->assertSame(900, Invoice::query()->latest('id')->firstOrFail()->total);

        $this->schedule($customer, [['currency' => 'usd', 'items' => [['price' => $price->id]], 'iterations' => 1]])
            ->assertStatus(400)->assertJsonPath('error.param', 'phases');
    }

    public function test_a_schedule_rejects_a_price_that_cannot_bill_in_the_currency(): void
    {
        $withOption = $this->priced(1000, ['eur' => ['unit_amount' => 900]]);
        $usdOnly = $this->priced(2000);
        $customer = $this->makeCustomer();

        $this->schedule($customer, [['currency' => 'eur', 'items' => [['price' => $usdOnly->id]], 'iterations' => 1]])
            ->assertStatus(400)->assertJsonPath('error.param', 'phases[0][items]');
        $this->schedule($customer, [
            ['currency' => 'eur', 'items' => [['price' => $withOption->id]], 'iterations' => 1],
            ['items' => [['price' => $usdOnly->id]], 'iterations' => 1],
        ])->assertStatus(400)->assertJsonPath('error.param', 'phases[1][items]');
        $this->schedule($customer, [
            ['currency' => 'eur', 'items' => [['price' => $withOption->id]], 'iterations' => 1],
            ['currency' => 'usd', 'items' => [['price' => $withOption->id]], 'iterations' => 1],
        ])->assertStatus(400)->assertJsonPath('error.param', 'phases[1][currency]');
        $this->schedule($customer, [['currency' => 'eur', 'items' => [['price' => $withOption->id]], 'add_invoice_items' => [['price' => $usdOnly->id]], 'iterations' => 1]])
            ->assertStatus(400)->assertJsonPath('error.param', 'phases[0][add_invoice_items]');

        $this->assertSame(0, SubscriptionSchedule::query()->count());
    }

    public function test_updating_a_running_schedule_keeps_its_currency(): void
    {
        $basic = $this->priced(1000, ['eur' => ['unit_amount' => 900]]);
        $pro = $this->priced(2500, ['eur' => ['unit_amount' => 2200]]);
        $usdOnly = $this->priced(2000);
        $id = $this->schedule($this->makeCustomer(), [['currency' => 'eur', 'items' => [['price' => $basic->id]], 'iterations' => 1]])->json('id');
        $current = SubscriptionSchedule::query()->findOrFail($id)->phases()->firstOrFail();
        $phase = ['start_date' => $current->start_date->getTimestamp(), 'items' => [['price' => $basic->id]], 'iterations' => 1];

        $this->postJson("/v1/subscription_schedules/{$id}", ['phases' => [$phase, ['items' => [['price' => $usdOnly->id]], 'iterations' => 1]]], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'phases[1][items]');
        $this->postJson("/v1/subscription_schedules/{$id}", ['phases' => [$phase, ['items' => [['price' => $pro->id]], 'iterations' => 1]]], $this->apiHeaders())
            ->assertOk()->assertJsonPath('phases.1.currency', 'eur');
    }

    // Customer portal

    public function test_the_portal_lists_and_schedules_plan_switches_in_the_customer_currency(): void
    {
        $start = CarbonImmutable::parse('2026-11-01 12:00:00');
        $this->travelTo($start);
        $product = $this->makeProduct();
        // In euro B is cheaper than A (2000 < 3000) although its default amount is higher (2000 > 1000).
        $a = $this->priced(1000, ['eur' => ['unit_amount' => 3000]], ['product' => $product]);
        $b = $this->priced(2000, ['eur' => ['unit_amount' => 2000]], ['product' => $product]);
        $usdOnly = $this->priced(500, [], ['product' => $product]);

        $config = $this->postJson('/v1/billing_portal/configurations', ['features' => ['subscription_update' => [
            'enabled' => true,
            'default_allowed_updates' => ['price'],
            'products' => [['product' => $product->id, 'prices' => [$a->id, $b->id, $usdOnly->id]]],
            'schedule_at_period_end' => ['conditions' => [['type' => 'decreasing_item_amount']]],
        ]]], $this->apiHeaders())->assertOk()->json();

        $customer = $this->makeCustomer(['currency' => 'eur']);
        $subscription = $this->makeSubscription($customer, $a);
        $this->assertSame(3000, Invoice::query()->findOrFail($subscription->latest_invoice_id)->total);

        $session = $this->postJson('/v1/billing_portal/sessions', ['customer' => $customer->id, 'configuration' => $config['id']], $this->apiHeaders())->json();
        $cookie = $this->get($session['url'])->getCookie('portal_session')->getValue();
        $page = $this->withCookie('portal_session', $cookie)->get("/portal/subscriptions/{$subscription->id}/update");

        $page->assertOk()->assertSee($b->id, false)->assertDontSee($usdOnly->id, false)->assertSee('20.00 EUR')->assertDontSee('20.00 USD');
        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $usdOnly->id])->assertSessionHas('error');

        $this->withCookie('portal_session', $cookie)->post("/portal/subscriptions/{$subscription->id}/update", ['price' => $b->id])->assertRedirect('/portal');

        $subscription->refresh();
        $this->assertNotNull($subscription->schedule_id);
        $this->assertSame($a->id, $subscription->items()->firstOrFail()->price_id);
        $this->assertSame('eur', SubscriptionSchedule::query()->findOrFail($subscription->schedule_id)->currency);

        $this->travelTo($subscription->current_period_end->addMinute());
        app(BillingEngine::class)->run();

        $subscription->refresh();
        $renewal = Invoice::query()->findOrFail($subscription->latest_invoice_id);
        $this->assertSame([$b->id, 'eur', 2000], [$subscription->items()->firstOrFail()->price_id, $renewal->currency, $renewal->total]);
    }

    // Payment links and pricing tables

    /** @param  array<string, mixed>  $params */
    private function link(Price $price, array $params = []): TestResponse
    {
        return $this->postJson('/v1/payment_links', $params + ['line_items' => [['price' => $price->id]]], $this->apiHeaders());
    }

    public function test_a_payment_link_with_a_currency_opens_sessions_and_subscriptions_in_it(): void
    {
        $price = $this->priced(1000, ['eur' => ['unit_amount' => 900], 'gbp' => ['unit_amount' => 800]]);

        $link = $this->postJson('/v1/payment_links', ['line_items' => [['price' => $price->id, 'quantity' => 2]], 'currency' => 'EUR'], $this->apiHeaders())
            ->assertOk()->assertJsonPath('currency', 'eur')->json();

        $response = $this->get($link['url'])->assertRedirect();
        $session = CheckoutSession::query()->sole();
        $this->assertSame(['eur', 1800, 900], [$session->currency, $session->amount_total, $session->items()->sole()->unit_amount]);

        $this->post('/c/pay/'.$this->token($response), ['email' => 'buyer@example.com']);

        $subscription = Subscription::query()->sole();
        $invoice = Invoice::query()->findOrFail($subscription->latest_invoice_id);
        $this->assertSame(['eur', 'eur', 'eur', 1800], [$subscription->currency, $subscription->customer->currency, $invoice->currency, $invoice->total]);
    }

    public function test_a_visitor_can_pick_a_currency_the_prices_support(): void
    {
        $price = $this->priced(1000, ['eur' => ['unit_amount' => 900], 'gbp' => ['unit_amount' => 800]]);
        $link = PaymentLink::query()->findOrFail($this->link($price, ['currency' => 'eur'])->json('id'));

        $this->get($link->url().'?currency=gbp')->assertRedirect();
        $this->get($link->url().'?currency=jpy')->assertRedirect();
        $this->get($link->url().'?currency=usd')->assertRedirect();
        $this->get($link->url())->assertRedirect();

        $this->assertSame([['gbp', 800], ['eur', 900], ['usd', 1000], ['eur', 900]], CheckoutSession::query()->orderBy('id')->get()->map(fn ($s) => [$s->currency, $s->amount_total])->all());

        $plain = PaymentLink::query()->findOrFail($this->link($price)->json('id'));
        $this->get($plain->url().'?currency=gbp')->assertRedirect();
        $this->get($plain->url())->assertRedirect();
        $this->assertSame([['gbp', 800], ['usd', 1000]], CheckoutSession::query()->latest('id')->limit(2)->get()->reverse()->values()->map(fn ($s) => [$s->currency, $s->amount_total])->all());
    }

    public function test_a_payment_link_currency_needs_an_amount_on_every_price(): void
    {
        $withOption = $this->priced(1000, ['eur' => ['unit_amount' => 900]]);
        $usdOnly = $this->priced(2000);

        $this->postJson('/v1/payment_links', ['line_items' => [['price' => $usdOnly->id]], 'currency' => 'eur'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'line_items');
        $this->postJson('/v1/payment_links', ['line_items' => [['price' => $withOption->id], ['price' => $usdOnly->id]]], $this->apiHeaders())->assertOk();

        $id = $this->postJson('/v1/payment_links', ['line_items' => [['price' => $withOption->id]]], $this->apiHeaders())->assertOk()->assertJsonPath('currency', 'usd')->json('id');
        $this->postJson("/v1/payment_links/{$id}", ['currency' => 'eur'], $this->apiHeaders())->assertOk()->assertJsonPath('currency', 'eur');
        $this->postJson("/v1/payment_links/{$id}", ['currency' => 'gbp'], $this->apiHeaders())->assertStatus(400);
        $this->getJson("/v1/payment_links/{$id}", $this->apiHeaders())->assertJsonPath('currency', 'eur');
    }

    public function test_a_pricing_table_switches_currency_when_every_price_supports_it(): void
    {
        $basic = $this->priced(1000, ['eur' => ['unit_amount' => 900], 'gbp' => ['unit_amount' => 800]], ['product' => $this->makeProduct(['name' => 'Basic'])]);
        $pro = $this->priced(3000, ['eur' => ['unit_amount' => 2700]], ['product' => $this->makeProduct(['name' => 'Pro'])]);

        $table = app(PricingTableService::class)->create(['name' => 'Plans', 'columns' => [
            ['product' => $basic->product_id, 'prices' => [$basic->id]],
            ['product' => $pro->product_id, 'prices' => [$pro->id]],
        ]]);
        $link = PaymentLink::query()->where('metadata->pricing_table', $table->id)->orderBy('id')->first();

        // gbp is missing on Pro, so only usd and eur are offered.
        $this->get($table->url())->assertOk()->assertSee('10.00 USD')->assertSee('30.00 USD')->assertSee('href="?currency=eur"', false)->assertDontSee('?currency=gbp', false);
        $this->get($table->url().'?currency=eur')->assertOk()->assertSee('9.00 EUR')->assertSee('27.00 EUR')->assertDontSee('10.00 USD')
            ->assertSee('href="'.$link->url().'?currency=eur"', false);
        $this->get($table->url().'?currency=gbp')->assertOk()->assertSee('10.00 USD')->assertDontSee('8.00 GBP');

        $this->get($link->url().'?currency=eur')->assertRedirect();
        $this->assertSame(['eur', 900], [CheckoutSession::query()->sole()->currency, CheckoutSession::query()->sole()->amount_total]);
    }

    public function test_a_pricing_table_without_a_shared_currency_shows_default_amounts_and_no_switch(): void
    {
        $basic = $this->priced(1000, ['eur' => ['unit_amount' => 900]], ['product' => $this->makeProduct(['name' => 'Basic'])]);
        $pro = $this->priced(3000, [], ['product' => $this->makeProduct(['name' => 'Pro'])]);

        $table = app(PricingTableService::class)->create(['name' => 'Plans', 'columns' => [
            ['product' => $basic->product_id, 'prices' => [$basic->id]],
            ['product' => $pro->product_id, 'prices' => [$pro->id]],
        ]]);

        $this->get($table->url().'?currency=eur')->assertOk()->assertSee('10.00 USD')->assertSee('30.00 USD')->assertDontSee('currency=', false);
    }

    // payment_links.customer_creation (one-time links)

    private function oneTime(int $usd, array $options = []): Price
    {
        return $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'unit_amount' => $usd, 'currency_options' => $options ?: null]);
    }

    private function buy(PaymentLink $link, string $query = ''): CheckoutSession
    {
        $response = $this->get($link->url().$query)->assertRedirect();
        $this->post('/c/pay/'.$this->token($response), ['email' => 'buyer@example.com', 'name' => 'Buyer']);

        return CheckoutSession::query()->latest('id')->firstOrFail()->refresh();
    }

    public function test_a_one_time_link_with_customer_creation_if_required_keeps_the_buyer_a_hidden_guest(): void
    {
        $price = $this->oneTime(1500, ['eur' => ['unit_amount' => 1300]]);
        $link = PaymentLink::query()->findOrFail($this->postJson('/v1/payment_links', ['line_items' => [['price' => $price->id, 'quantity' => 2]]], $this->apiHeaders())
            ->assertOk()->assertJsonPath('customer_creation', 'if_required')->json('id'));

        $session = $this->buy($link);

        $invoice = Invoice::query()->sole();
        $guest = Customer::query()->sole();
        $this->assertSame(['payment', 'if_required', 'complete', 'unpaid', null, $invoice->id], [$session->mode, $session->customer_creation, $session->status, $session->payment_status, $session->customer_id, $session->invoice_id]);
        $this->assertSame(['usd', 3000, 3000, 'buyer@example.com'], [$invoice->currency, $invoice->total, $session->amount_total, $session->customer_details['email']]);
        $this->assertSame([$guest->id, true, null], [$invoice->customer_id, $guest->guest, $session->subscription_id]);

        $this->getJson('/v1/customers', $this->apiHeaders())->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/v1/customers/search?query='.urlencode("email:'buyer@example.com'"), $this->apiHeaders())->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, Event::query()->where('type', 'customer.created')->count());
        $this->getJson("/v1/checkout/sessions/{$session->id}", $this->apiHeaders())->assertJsonPath('customer', null)->assertJsonPath('mode', 'payment');
    }

    public function test_a_one_time_link_with_customer_creation_always_creates_a_listed_customer(): void
    {
        $price = $this->oneTime(1500, ['eur' => ['unit_amount' => 1300]]);
        $link = PaymentLink::query()->findOrFail($this->postJson('/v1/payment_links', ['line_items' => [['price' => $price->id, 'quantity' => 2]], 'customer_creation' => 'always'], $this->apiHeaders())->json('id'));

        $session = $this->buy($link, '?currency=eur');

        $customer = Customer::query()->sole();
        $invoice = Invoice::query()->sole();
        $this->assertSame([$customer->id, false, 'buyer@example.com'], [$session->customer_id, $customer->guest, $customer->email]);
        $this->assertSame(['eur', 2600, $customer->id], [$invoice->currency, $invoice->total, $invoice->customer_id]);
        $this->getJson('/v1/customers', $this->apiHeaders())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $customer->id);
        $this->assertSame(1, Event::query()->where('type', 'customer.created')->count());
    }

    public function test_customer_creation_only_applies_to_payment_mode_and_links_keep_modes_apart(): void
    {
        $oneTime = $this->oneTime(1500);
        $recurring = $this->priced(1000);

        $this->postJson('/v1/payment_links', ['line_items' => [['price' => $oneTime->id]], 'subscription_data' => ['trial_period_days' => 3]], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'subscription_data');
        $this->postJson('/v1/checkout/sessions', ['mode' => 'subscription', 'customer_creation' => 'always', 'line_items' => [['price' => $recurring->id]], 'success_url' => 'https://example.com/ok'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'customer_creation');
        $this->postJson('/v1/checkout/sessions', ['mode' => 'payment', 'line_items' => [['price' => $recurring->id]], 'success_url' => 'https://example.com/ok'], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'line_items');

        // A subscription link ignores customer_creation: it always creates the customer.
        $link = PaymentLink::query()->findOrFail($this->postJson('/v1/payment_links', ['line_items' => [['price' => $recurring->id]], 'customer_creation' => 'if_required'], $this->apiHeaders())->json('id'));
        $this->buy($link);
        $this->assertFalse(Customer::query()->sole()->guest);
    }
}
