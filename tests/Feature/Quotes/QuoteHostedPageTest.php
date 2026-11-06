<?php

namespace Tests\Feature\Quotes;

use App\Models\Event;
use App\Models\Quote;
use Tests\TestCase;

class QuoteHostedPageTest extends TestCase
{
    /** @return array{0: array<string, mixed>, 1: string} the open quote and its page path */
    private function openQuote(array $params = []): array
    {
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['unit_amount' => 2500]);
        $headers = $this->apiHeaders();

        $quote = $this->postJson('/v1/quotes', $params + [
            'customer' => $customer->id, 'line_items' => [['price' => $price->id, 'quantity' => 2]], 'header' => 'Your offer', 'footer' => 'Net 30',
        ], $headers)->assertOk()->json();
        $open = $this->postJson("/v1/quotes/{$quote['id']}/finalize", [], $headers)->assertOk()->json();

        return [$open, parse_url($open['hosted_quote_url'], PHP_URL_PATH)];
    }

    public function test_customer_reads_and_accepts_the_quote_from_the_hosted_page(): void
    {
        [$quote, $path] = $this->openQuote();

        $this->get($path)->assertOk()->assertSee('Your offer')->assertSee('Net 30')->assertSee('50.00 USD')->assertSee('Accept quote')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private');
        $pdf = $this->get("{$path}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->post("{$path}/accept")->assertRedirect($path);
        $accepted = Quote::query()->findOrFail($quote['id']);
        $this->assertSame('accepted', $accepted->status);
        $this->assertNotNull($accepted->subscription_id);

        $this->get($path)->assertOk()->assertSee('Accepted')->assertDontSee('Accept quote')->assertSee('View invoice');
        $this->post("{$path}/accept")->assertRedirect($path);
        $this->get($path)->assertSee('Accepted')->assertDontSee('only open quotes');
        $this->assertSame(1, Event::query()->where('type', 'quote.accepted')->count());
    }

    public function test_tokens_are_unguessable_and_dead_quotes_are_gone(): void
    {
        $this->get('/q/'.str_repeat('a', 64))->assertNotFound();
        $this->get('/q/short')->assertNotFound();
        $this->post('/q/'.str_repeat('a', 64).'/accept')->assertNotFound();

        $draft = $this->postJson('/v1/quotes', [
            'customer' => $this->makeCustomer()->id, 'line_items' => [['price' => $this->makePrice()->id]],
        ], $this->apiHeaders())->assertOk()->json();
        $this->assertNull(Quote::query()->findOrFail($draft['id'])->hosted_token);

        [$quote, $path] = $this->openQuote(['expires_at' => now()->addDay()->getTimestamp()]);
        $this->travel(2)->days();
        $this->get($path)->assertStatus(410)->assertSee('no longer available');
        $this->post("{$path}/accept")->assertStatus(410);
        $this->assertSame('canceled', Quote::query()->findOrFail($quote['id'])->status);
        $this->travelBack();

        [$canceled, $canceledPath] = $this->openQuote();
        $this->postJson("/v1/quotes/{$canceled['id']}/cancel", [], $this->apiHeaders())->assertOk();
        $this->get($canceledPath)->assertStatus(410);
    }
}
