<?php

namespace Tests\Feature\Quotes;

use App\Billing\Services\BillingEngine;
use App\Billing\Services\TestClockService;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Price;
use App\Models\PromotionCode;
use App\Models\Quote;
use App\Models\Subscription;
use App\Models\TaxRate;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class QuoteApiTest extends TestCase
{
    private Customer $customer;

    private Price $monthly;

    private Price $setup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = $this->makeCustomer();
        $this->monthly = $this->makePrice(['unit_amount' => 1000]);
        $this->setup = $this->makePrice(['unit_amount' => 500, 'type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null]);
    }

    /** @param  array<string, mixed>  $params */
    private function makeQuote(array $params = [], ?array $headers = null)
    {
        return $this->postJson('/v1/quotes', $params + [
            'customer' => $this->customer->id,
            'line_items' => [['price' => $this->monthly->id, 'quantity' => 2], ['price' => $this->setup->id, 'quantity' => 1]],
        ], $headers ?? $this->apiHeaders());
    }

    private function open(array $params = []): array
    {
        $quote = $this->makeQuote($params)->assertOk()->json();

        return $this->postJson("/v1/quotes/{$quote['id']}/finalize", [], $this->apiHeaders())->assertOk()->json();
    }

    /** @return list<string> */
    private function events(): array
    {
        return Event::query()->oldest('id')->pluck('type')->filter(fn (string $t) => str_starts_with($t, 'quote.'))->values()->all();
    }

    public function test_draft_is_priced_like_its_first_invoice_and_lifecycle_events_fire(): void
    {
        Coupon::create(['public_id' => 'TEN', 'name' => 'Ten off', 'percent_off' => 10, 'duration' => 'once']);

        $quote = $this->makeQuote(['discounts' => [['coupon' => 'TEN']], 'header' => 'Annual deal', 'metadata' => ['deal' => '7']])->assertOk()
            ->assertJsonPath('object', 'quote')
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('number', null)
            ->assertJsonPath('amount_subtotal', 2500)
            ->assertJsonPath('total_details.amount_discount', 250)
            ->assertJsonPath('amount_total', 2250)
            ->assertJsonPath('computed.upfront.amount_total', 2250)
            ->assertJsonPath('computed.recurring.amount_subtotal', 2000)
            ->assertJsonPath('computed.recurring.amount_total', 2000)
            ->assertJsonPath('computed.recurring.interval', 'month')
            ->assertJsonPath('hosted_quote_url', null)
            ->json();

        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $quote['expires_at'], 5);

        $this->getJson("/v1/quotes/{$quote['id']}/line_items", $this->apiHeaders())->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.quantity', 2)->assertJsonPath('data.0.amount_discount', 200);
        $this->getJson("/v1/quotes/{$quote['id']}/line_items?expand[]=data.price", $this->apiHeaders())->assertOk()->assertJsonPath('data.0.price.object', 'price');
        $this->getJson("/v1/quotes/{$quote['id']}/computed_upfront_line_items", $this->apiHeaders())->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.1.amount_total', 450);
        $this->getJson("/v1/quotes?status=draft&customer={$this->customer->id}", $this->apiHeaders())->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/v1/quotes/{$quote['id']}?expand[]=customer&expand[]=line_items", $this->apiHeaders())->assertOk()
            ->assertJsonPath('customer.email', 'jenny@example.com')->assertJsonCount(2, 'line_items.data');

        $this->postJson("/v1/quotes/{$quote['id']}", [
            'line_items' => [['price' => $this->monthly->id, 'quantity' => 5]], 'discounts' => '', 'footer' => 'Thanks', 'metadata' => ['deal' => '', 'stage' => 'x'],
        ], $this->apiHeaders())->assertOk()
            ->assertJsonPath('amount_total', 5000)->assertJsonPath('discounts', [])->assertJsonPath('footer', 'Thanks')
            ->assertJsonPath('metadata', ['stage' => 'x'])->assertJsonPath('computed.recurring.amount_total', 5000);

        $open = $this->postJson("/v1/quotes/{$quote['id']}/finalize", [], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'open')->assertJsonPath('number', 'QT-INV-0001-1')->json();
        $this->assertStringContainsString('/q/', $open['hosted_quote_url']);
        $this->assertNotNull($open['status_transitions']['finalized_at']);

        $this->postJson("/v1/quotes/{$quote['id']}", ['footer' => 'Late'], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_not_draft');
        $this->postJson("/v1/quotes/{$quote['id']}/finalize", [], $this->apiHeaders())->assertStatus(400);
        $this->assertSame(['quote.created', 'quote.finalized'], $this->events());
        $this->assertSame('QT-INV-0002-1', $this->open()['number']);
    }

    public function test_accept_starts_the_subscription_with_one_time_items_discount_and_trial(): void
    {
        Coupon::create(['public_id' => 'TEN', 'name' => 'Ten off', 'percent_off' => 10, 'duration' => 'forever']);

        $quote = $this->open([
            'discounts' => [['coupon' => 'TEN']],
            'subscription_data' => ['description' => 'Acme plan', 'metadata' => ['po' => '42']],
        ]);
        $accepted = $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'accepted')->json();

        $subscription = Subscription::query()->findOrFail($accepted['subscription']);
        $invoice = Invoice::query()->with('lines')->findOrFail($accepted['invoice']);
        $this->assertSame($subscription->latest_invoice_id, $invoice->id);
        $this->assertSame($this->customer->id, $subscription->customer_id);
        $this->assertSame(['Acme plan', ['po' => '42']], [$subscription->description, $subscription->metadata]);
        $this->assertSame(2250, $invoice->total);
        $this->assertCount(2, $invoice->lines);
        $this->assertSame('incomplete', $subscription->status->value);
        $this->assertSame(['quote.created', 'quote.finalized', 'quote.accepted'], $this->events());

        $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_not_open');
        $this->postJson("/v1/quotes/{$quote['id']}/cancel", [], $this->apiHeaders())->assertStatus(400);

        $trial = $this->open(['subscription_data' => ['trial_period_days' => 14]]);
        $this->assertSame(500, $trial['computed']['upfront']['amount_total']);
        $this->assertSame(2000, $trial['computed']['recurring']['amount_total']);
        $trialSub = Subscription::query()->findOrFail($this->postJson("/v1/quotes/{$trial['id']}/accept", [], $this->apiHeaders())->assertOk()->json('subscription'));
        $this->assertSame('trialing', $trialSub->status->value);
    }

    public function test_quote_without_recurring_items_becomes_a_finalized_invoice(): void
    {
        $quote = $this->open([
            'line_items' => [['price' => $this->setup->id, 'quantity' => 3]],
            'collection_method' => 'send_invoice', 'days_until_due' => 14,
        ]);
        $this->assertNull($quote['computed']['recurring']);

        $accepted = $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertOk()
            ->assertJsonPath('subscription', null)->json();

        $invoice = Invoice::query()->findOrFail($accepted['invoice']);
        $this->assertSame(['open', 1500, 'send_invoice'], [$invoice->status->value, $invoice->total, $invoice->collection_method->value]);
        $this->assertNotNull($invoice->due_date);
    }

    public function test_inline_price_data_stays_out_of_the_catalog(): void
    {
        $quote = $this->makeQuote(['line_items' => [[
            'price_data' => ['currency' => 'usd', 'product' => $this->monthly->product_id, 'unit_amount' => 777, 'recurring' => ['interval' => 'month']],
            'quantity' => 1,
        ]]])->assertOk()->assertJsonPath('amount_total', 777)->json();

        $this->postJson("/v1/quotes/{$quote['id']}/finalize", [], $this->apiHeaders())->assertOk();
        $accepted = $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertOk()->json();

        $this->assertSame(777, Invoice::query()->findOrFail($accepted['invoice'])->total);
        $this->assertFalse(Price::query()->where('unit_amount', 777)->value('active'));

        $this->makeQuote(['line_items' => [['price' => $this->monthly->id, 'price_data' => ['currency' => 'usd']]]])->assertStatus(400);
    }

    public function test_cancel_pdf_and_validation(): void
    {
        $draft = $this->makeQuote()->assertOk()->json();
        $this->getJson("/v1/quotes/{$draft['id']}/pdf", $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_not_finalized');

        $open = $this->open();
        $pdf = $this->get("/v1/quotes/{$open['id']}/pdf", $this->apiHeaders())->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->postJson("/v1/quotes/{$draft['id']}/cancel", [], $this->apiHeaders())->assertOk()->assertJsonPath('status', 'canceled');
        $this->postJson("/v1/quotes/{$open['id']}/cancel", [], $this->apiHeaders())->assertOk();
        $this->assertSame(['quote.created', 'quote.created', 'quote.finalized', 'quote.canceled', 'quote.canceled'], $this->events());
        $this->postJson("/v1/quotes/{$open['id']}/accept", [], $this->apiHeaders())->assertStatus(400);

        $this->getJson('/v1/quotes?customer[]=x', $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.param', 'customer');
        $this->getJson('/v1/quotes?status=expired', $this->apiHeaders())->assertStatus(400);
        $this->makeQuote(['line_items' => []])->assertStatus(400);
        $this->makeQuote(['bogus' => 1])->assertStatus(400)->assertJsonPath('error.code', 'parameter_unknown');
        $this->makeQuote(['customer' => 'cus_missing'])->assertStatus(400)->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'customer');
        $this->makeQuote(['days_until_due' => 7])->assertStatus(400);
        $this->makeQuote(['expires_at' => now()->subDay()->getTimestamp()])->assertStatus(400);
        $this->makeQuote(['subscription_data' => ['trial_period_days' => 5, 'effective_date' => now()->addMonth()->getTimestamp()]])->assertStatus(400);
        $this->makeQuote(['line_items' => [['price' => $this->setup->id]], 'subscription_data' => ['trial_period_days' => 5]])->assertStatus(400);
    }

    public function test_open_quotes_warn_three_days_ahead_and_are_canceled_after_expiry(): void
    {
        $quote = $this->open(['expires_at' => now()->addDays(10)->getTimestamp()]);

        $this->travel(6)->days();
        app(BillingEngine::class)->run();
        $this->assertSame(['quote.created', 'quote.finalized'], $this->events());

        $this->travel(2)->days();
        app(BillingEngine::class)->run();
        app(BillingEngine::class)->run();
        $this->assertSame(['quote.created', 'quote.finalized', 'quote.will_expire'], $this->events());

        $this->travel(3)->days();
        app(BillingEngine::class)->run();
        $this->getJson("/v1/quotes/{$quote['id']}", $this->apiHeaders())->assertOk()->assertJsonPath('status', 'canceled');
        $this->assertSame('quote.canceled', last($this->events()));
        $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertStatus(400);
    }

    public function test_accepting_a_lapsed_quote_cancels_it_and_a_revision_replaces_its_source(): void
    {
        $lapsing = $this->open(['expires_at' => now()->addDay()->getTimestamp()]);
        $this->travel(2)->days();
        $this->postJson("/v1/quotes/{$lapsing['id']}/accept", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_expired');
        $this->assertSame('canceled', Quote::query()->findOrFail($lapsing['id'])->status);
        $this->travelBack();

        $original = $this->open();
        $revise = fn (string $id, array $params = []) => $this->postJson('/v1/quotes', ['from_quote' => ['quote' => $id, 'is_revision' => 'true']] + $params, $this->apiHeaders());
        $revision = $revise($original['id'], ['line_items' => [['price' => $this->monthly->id, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('from_quote.quote', $original['id'])->assertJsonPath('from_quote.is_revision', true)->json();
        $this->assertSame(1000, $revision['amount_total']);
        $sibling = $revise($original['id'])->assertOk()->assertJsonPath('amount_total', 2500)->json();

        // Finalizing a revision cancels the open quote of the chain, so the original can no longer be accepted.
        $this->postJson("/v1/quotes/{$revision['id']}/finalize", [], $this->apiHeaders())->assertOk()->assertJsonPath('number', 'QT-INV-0002-2');
        $this->assertSame('canceled', Quote::query()->findOrFail($original['id'])->status);
        $this->postJson("/v1/quotes/{$original['id']}/accept", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_not_open');

        $second = $revise($revision['id'])->assertOk()->json();
        $this->postJson("/v1/quotes/{$second['id']}/finalize", [], $this->apiHeaders())->assertOk()->assertJsonPath('number', 'QT-INV-0002-3');
        $this->assertSame('canceled', Quote::query()->findOrFail($revision['id'])->status);

        // Accepting a quote of the chain cancels the other revisions, drafts included.
        $this->postJson("/v1/quotes/{$second['id']}/accept", [], $this->apiHeaders())->assertOk();
        $this->assertSame('canceled', Quote::query()->findOrFail($sibling['id'])->status);
        $this->assertSame(1, Subscription::query()->count());

        // Plain copies: any quote that is not canceled; revisions only of open quotes.
        $draft = $this->makeQuote()->assertOk()->json();
        $this->postJson('/v1/quotes', ['from_quote' => ['quote' => $second['id']]], $this->apiHeaders())->assertOk()
            ->assertJsonPath('status', 'draft')->assertJsonPath('from_quote.is_revision', false)->assertJsonPath('amount_total', 1000);
        $this->postJson('/v1/quotes', ['from_quote' => ['quote' => $draft['id']]], $this->apiHeaders())->assertOk();
        $revise($draft['id'])->assertStatus(400)->assertJsonPath('error.code', 'quote_not_open');
        $this->postJson('/v1/quotes', ['from_quote' => ['quote' => $original['id']]], $this->apiHeaders())->assertStatus(400);
    }

    public function test_drafts_expire_too_and_the_customer_and_discounts_are_checked(): void
    {
        $draft = $this->makeQuote(['expires_at' => now()->addDay()->getTimestamp()])->assertOk()->json();
        $this->postJson("/v1/quotes/{$draft['id']}", ['customer' => $this->makeCustomer()->id], $this->apiHeaders())
            ->assertStatus(400)->assertJsonPath('error.param', 'customer');
        $this->travel(2)->days();
        app(BillingEngine::class)->run();
        $this->assertSame('canceled', Quote::query()->findOrFail($draft['id'])->status);
        $this->postJson("/v1/quotes/{$draft['id']}/finalize", [], $this->apiHeaders())->assertStatus(400)->assertJsonPath('error.code', 'quote_expired');

        $other = $this->makeCustomer(['email' => 'other@example.com']);
        $coupon = Coupon::create(['public_id' => 'VIP', 'name' => 'VIP', 'percent_off' => 20, 'duration' => 'forever']);
        $code = PromotionCode::create(['coupon_id' => $coupon->id, 'code' => 'VIP20', 'customer_id' => $other->id]);
        $this->makeQuote(['discounts' => [['promotion_code' => $code->id]]])->assertStatus(400)->assertJsonPath('error.code', 'promotion_code_customer_mismatch');
        Coupon::create(['public_id' => 'EUR5', 'name' => 'Five euro', 'amount_off' => 500, 'currency' => 'eur', 'duration' => 'once']);
        $this->makeQuote(['discounts' => [['coupon' => 'EUR5']]])->assertStatus(400)->assertJsonPath('error.code', 'coupon_currency_mismatch');
        $this->makeQuote(['header' => str_repeat('h', 51)])->assertStatus(400);
    }

    public function test_tax_and_the_trial_invoice_match_the_computed_amounts(): void
    {
        $tax = TaxRate::create(['display_name' => 'VAT', 'percentage' => '10', 'inclusive' => false]);
        $this->customer->update(['default_tax_rates' => [$tax->id]]);
        Coupon::create(['public_id' => 'FIVE', 'name' => 'Five off', 'amount_off' => 500, 'currency' => 'usd', 'duration' => 'once']);

        // 2 x 1000 + 500 = 2500, 500 off once = 2000, +10% = 2200; recurring 2000 +10% = 2200.
        $quote = $this->open(['discounts' => [['coupon' => 'FIVE']]]);
        $this->assertSame([2500, 2200, 200, 500], [$quote['amount_subtotal'], $quote['amount_total'], $quote['total_details']['amount_tax'], $quote['total_details']['amount_discount']]);
        $this->assertSame(2200, $quote['computed']['recurring']['amount_total']);
        $accepted = $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertOk()->json();
        $this->assertSame(2200, Invoice::query()->findOrFail($accepted['invoice'])->total);

        // A trial defers the recurring lines: only the one-time line is due now (500 + 10% = 550).
        $trial = $this->open(['subscription_data' => ['trial_period_days' => 7]]);
        $this->assertSame(550, $trial['computed']['upfront']['amount_total']);
        $accepted = $this->postJson("/v1/quotes/{$trial['id']}/accept", [], $this->apiHeaders())->assertOk()->json();
        $this->assertSame(550, Invoice::query()->findOrFail($accepted['invoice'])->total);
    }

    public function test_a_discount_refused_at_acceptance_rolls_the_acceptance_back(): void
    {
        $coupon = Coupon::create(['public_id' => 'HALF', 'name' => 'Half', 'percent_off' => 50, 'duration' => 'forever']);
        $code = PromotionCode::create(['coupon_id' => $coupon->id, 'code' => 'ONLYONE', 'max_redemptions' => 1]);
        $first = $this->open(['discounts' => [['promotion_code' => $code->id]]]);
        $second = $this->open(['discounts' => [['promotion_code' => $code->id]], 'line_items' => [[
            'price_data' => ['currency' => 'usd', 'product' => $this->monthly->product_id, 'unit_amount' => 900, 'recurring' => ['interval' => 'month']],
        ]]]);

        $this->postJson("/v1/quotes/{$first['id']}/accept", [], $this->apiHeaders())->assertOk();
        $this->assertSame(1, $code->fresh()->times_redeemed);

        $this->postJson("/v1/quotes/{$second['id']}/accept", [], $this->apiHeaders())->assertStatus(400);
        $this->assertSame('open', Quote::query()->findOrFail($second['id'])->status);
        $this->assertSame(1, Subscription::query()->count());
        $this->assertFalse(Price::query()->where('unit_amount', 900)->value('active'));
        $this->assertSame(1, collect($this->events())->filter(fn (string $t) => $t === 'quote.accepted')->count());
    }

    public function test_quotes_of_test_clock_customers_run_at_the_clock_time(): void
    {
        $clock = app(TestClockService::class)->create(CarbonImmutable::now()->subDays(20), 'Quotes');
        $this->customer->update(['test_clock_id' => $clock->id]);

        // Already past on the wall clock, still ahead on the test clock: the quote stays open.
        $quote = $this->open(['expires_at' => $clock->frozen_time->addDays(5)->getTimestamp()]);
        $this->getJson("/v1/quotes/{$quote['id']}", $this->apiHeaders())->assertOk()->assertJsonPath('status', 'open');
        $this->assertSame($clock->frozen_time->addDays(30)->getTimestamp(), $this->makeQuote()->json('expires_at'));
        $this->assertSame($clock->frozen_time->addDays(30)->getTimestamp(), $this->postJson('/v1/quotes', ['from_quote' => ['quote' => $quote['id']]], $this->apiHeaders())->json('expires_at'));

        $accepted = $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders())->assertOk()->json();
        $this->assertSame($clock->frozen_time->getTimestamp(), $accepted['status_transitions']['accepted_at']);
        $this->assertSame($clock->frozen_time->getTimestamp(), Subscription::query()->findOrFail($accepted['subscription'])->start_date->getTimestamp());
    }

    public function test_restricted_keys_need_the_quotes_scope_and_accounts_are_isolated(): void
    {
        $quote = $this->open();
        $read = $this->restrictedHeaders(['quotes' => 'read']);

        $this->getJson("/v1/quotes/{$quote['id']}", $read)->assertOk();
        $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $read)->assertStatus(403);
        $this->makeQuote([], $this->restrictedHeaders(['customers' => 'write']))->assertStatus(403);
        $this->getJson('/v1/quotes', $this->restrictedHeaders(['customers' => 'write']))->assertStatus(403);
        $this->makeQuote([], $this->restrictedHeaders(['quotes' => 'write']))->assertOk();

        $other = $this->createAccount('Other Co');
        $this->getJson("/v1/quotes/{$quote['id']}", $this->apiHeaders(false, $other))->assertStatus(404);
        $this->postJson("/v1/quotes/{$quote['id']}/accept", [], $this->apiHeaders(false, $other))->assertStatus(404);
        $this->makeQuote([], $this->apiHeaders(false, $other))->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
        $this->getJson('/v1/quotes', $this->apiHeaders(true))->assertOk()->assertJsonCount(0, 'data');
    }
}
