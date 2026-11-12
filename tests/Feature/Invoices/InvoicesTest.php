<?php

namespace Tests\Feature\Invoices;

use App\Billing\Services\CustomerBalanceService;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\TaxRate;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoicesTest extends TestCase
{
    /** @return array<string, string> */
    private function h(): array
    {
        return $this->apiHeaders();
    }

    private function item(string $customer, int $amount, array $extra = []): array
    {
        return $this->postJson('/v1/invoiceitems', ['customer' => $customer, 'amount' => $amount, 'currency' => 'usd', 'description' => 'Setup'] + $extra, $this->h())
            ->assertOk()->json();
    }

    private function draft(string $customer, array $extra = []): array
    {
        return $this->postJson('/v1/invoices', ['customer' => $customer, 'pending_invoice_items_behavior' => 'include'] + $extra, $this->h())
            ->assertOk()->json();
    }

    private function eventTypes(): array
    {
        return Event::query()->orderBy('id')->pluck('type')->all();
    }

    public function test_pending_items_flow_into_a_draft_that_finalizes_numbers_and_pays(): void
    {
        $customer = $this->makeCustomer();
        $item = $this->item($customer->id, 5000);
        $this->assertNull($item['invoice']);
        $this->item($customer->id, 2500, ['description' => 'Training']);

        $draft = $this->draft($customer->id);
        $this->assertSame('draft', $draft['status']);
        $this->assertSame(7500, $draft['total']);
        $this->assertNull($draft['number']);
        $this->assertFalse($draft['auto_advance']);
        $this->assertNull($draft['hosted_invoice_url']);
        $this->assertSame([], $this->getJson('/v1/invoiceitems?pending=true', $this->h())->json('data'));

        $open = $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->assertOk()->json();
        $this->assertSame('open', $open['status']);
        $this->assertMatchesRegularExpression('/^INV-000001$/', $open['number']);
        $this->assertSame(7500, $open['amount_remaining']);
        $this->assertStringContainsString('/i/', $open['hosted_invoice_url']);

        $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_not_draft');
        $this->postJson("/v1/invoiceitems/{$item['id']}", ['amount' => 1], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_not_editable');

        $this->postJson("/v1/invoices/{$draft['id']}/pay", [], $this->h())->assertStatus(400)->assertJsonPath('error.param', 'payment_reference');

        $paid = $this->postJson("/v1/invoices/{$draft['id']}/pay", ['payment_reference' => 'bank-1'], $this->h())->assertOk()->json();
        $this->assertSame('paid', $paid['status']);
        $this->assertSame(7500, $paid['amount_paid']);

        $again = $this->postJson("/v1/invoices/{$draft['id']}/pay", ['payment_reference' => 'bank-1'], $this->h())->assertOk()->json();
        $this->assertSame('paid', $again['status']);
        $this->postJson("/v1/invoices/{$draft['id']}/pay", ['payment_reference' => 'bank-2'], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_already_paid');

        $this->assertSame(
            ['invoiceitem.created', 'invoiceitem.created', 'invoice.created', 'invoiceitem.updated', 'invoiceitem.updated', 'invoice.finalized', 'invoice.payment_requested', 'invoice_payment.paid', 'invoice.payment_succeeded', 'invoice.paid'],
            $this->eventTypes(),
        );

        $second = $this->draft($customer->id);
        $this->item($customer->id, 100);
        $next = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include'], $this->h())->json();
        $this->postJson("/v1/invoices/{$next['id']}/finalize", [], $this->h())->assertJsonPath('number', 'INV-000002');
        $this->assertSame('draft', $second['status']);
    }

    public function test_search_by_status_number_total_customer_and_metadata(): void
    {
        $customer = $this->makeCustomer();
        $this->item($customer->id, 5000);
        $big = $this->draft($customer->id, ['metadata' => ['order' => 'A-17']]);
        $big = $this->postJson("/v1/invoices/{$big['id']}/finalize", [], $this->h())->json();
        $other = $this->makeCustomer();
        $this->item($other->id, 900);
        $small = $this->draft($other->id);

        $ids = fn (string $query, array $extra = []) => collect($this->getJson('/v1/invoices/search?'.http_build_query(['query' => $query] + $extra), $this->h())
            ->assertOk()->assertJsonPath('object', 'search_result')->json('data'))->pluck('id')->all();

        $this->assertSame([$big['id']], $ids("status:'open' AND total>=5000"));
        $this->assertSame([$big['id']], $ids("number~'000001'"));
        $this->assertSame([$small['id']], $ids("customer:'{$other->id}'"));
        $this->assertSame([$big['id']], $ids("metadata['order']:'A-17'"));
        $this->assertSame([$small['id']], $ids('-status:\'open\' AND total<1000'));
        $this->assertSame([$small['id']], $ids('created>1', ['limit' => 1]));
        $next = $this->getJson('/v1/invoices/search?'.http_build_query(['query' => 'created>1', 'limit' => 1]), $this->h())->assertJsonPath('has_more', true)->json('next_page');
        $this->assertSame([$big['id']], $ids('created>1', ['limit' => 1, 'page' => $next]));

        $this->getJson('/v1/invoices/search?'.http_build_query(['query' => "customer:'{$customer->id}'"]), $this->apiHeaders(livemode: true))->assertOk()->assertJsonPath('data', []);
        foreach ([base64_encode('10001'), base64_encode('-1'), 'not-a-cursor'] as $page) {
            $this->getJson('/v1/invoices/search?'.http_build_query(['query' => 'created>1', 'page' => $page]), $this->h())->assertStatus(400)->assertJsonPath('error.param', 'page');
        }
        foreach (["status:'bogus'", "nope:'x'", "total~'50'", "total:'abc'"] as $bad) {
            $this->getJson('/v1/invoices/search?query='.urlencode($bad), $this->h())->assertStatus(400)->assertJsonPath('error.param', 'query');
        }
    }

    public function test_zero_total_invoice_is_paid_at_finalize_and_balance_is_applied(): void
    {
        $customer = $this->makeCustomer();
        app(CustomerBalanceService::class)->apply($customer, -3000, 'adjustment', 'usd');
        $this->item($customer->id, 2000);

        $invoice = $this->draft($customer->id);
        $final = $this->postJson("/v1/invoices/{$invoice['id']}/finalize", [], $this->h())->assertOk()->json();

        $this->assertSame('paid', $final['status']);
        $this->assertSame(0, $final['amount_due']);
        $this->assertSame(-3000, $final['starting_balance']);
        $this->assertSame(-1000, $final['ending_balance']);
        $this->assertSame(-1000, $customer->refresh()->balance);
        $this->assertContains('invoice.paid', $this->eventTypes());
        $this->assertNotContains('invoice.payment_succeeded', $this->eventTypes());
    }

    public function test_discounts_and_tax_apply_per_line_and_overpayment_credits_the_balance(): void
    {
        $customer = $this->makeCustomer();
        $tax = TaxRate::create(['display_name' => 'VAT', 'percentage' => '10', 'inclusive' => false]);
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'once'], $this->h())->assertOk()->json();

        $this->item($customer->id, 10000, ['tax_rates' => [$tax->id]]);
        $invoice = $this->draft($customer->id, ['discounts' => [['coupon' => $coupon['id']]]]);

        $this->assertSame(10000, $invoice['subtotal']);
        $this->assertSame(5000, $invoice['total_discount_amount']);
        $this->assertSame(500, $invoice['total_taxes'][0]['amount']);
        $this->assertSame(5500, $invoice['total']);

        $open = $this->postJson("/v1/invoices/{$invoice['id']}/finalize", [], $this->h())->json();
        $paid = $this->postJson("/v1/invoices/{$invoice['id']}/pay", ['payment_reference' => 'ref', 'amount' => 6000], $this->h())->assertOk()->json();

        $this->assertSame(5500, $open['amount_due']);
        $this->assertSame(500, $paid['amount_overpaid']);
        $this->assertSame(-500, $customer->refresh()->balance);
    }

    public function test_void_uncollectible_and_failed_payment_transitions_are_guarded(): void
    {
        $customer = $this->makeCustomer();
        $this->item($customer->id, 1000);
        $invoice = $this->draft($customer->id);

        $this->postJson("/v1/invoices/{$invoice['id']}/void", [], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_not_voidable');
        $this->postJson("/v1/invoices/{$invoice['id']}/payment_failed", [], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_not_open');
        $this->postJson("/v1/invoices/{$invoice['id']}/finalize", [], $this->h())->assertOk();

        $failed = $this->postJson("/v1/invoices/{$invoice['id']}/payment_failed", ['failure_code' => 'card_declined'], $this->h())->assertOk()->json();
        $this->assertTrue($failed['attempted']);
        $this->assertSame('card_declined', $failed['last_payment_error']['code']);
        $this->assertContains('invoice.payment_failed', $this->eventTypes());

        $this->postJson("/v1/invoices/{$invoice['id']}/send", [], $this->h())->assertOk();
        $this->postJson("/v1/invoices/{$invoice['id']}/mark_uncollectible", [], $this->h())->assertOk()->assertJsonPath('status', 'uncollectible');
        $this->postJson("/v1/invoices/{$invoice['id']}/mark_uncollectible", [], $this->h())->assertOk();
        $this->postJson("/v1/invoices/{$invoice['id']}/void", [], $this->h())->assertOk()->assertJsonPath('status', 'void');
        $this->postJson("/v1/invoices/{$invoice['id']}/void", [], $this->h())->assertOk();
        $this->postJson("/v1/invoices/{$invoice['id']}/pay", ['payment_reference' => 'x'], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_not_payable');

        $this->assertSame(1, collect($this->eventTypes())->filter(fn ($t) => $t === 'invoice.voided')->count());
        $this->assertSame(1, collect($this->eventTypes())->filter(fn ($t) => $t === 'invoice.marked_uncollectible')->count());
    }

    public function test_upcoming_preview_persists_nothing_and_matches_the_real_renewal(): void
    {
        $customer = $this->makeCustomer();
        $subscription = $this->makeSubscription($customer);
        $this->item($customer->id, 700, ['subscription' => $subscription->id]);
        $before = Invoice::query()->count();
        $events = Event::query()->count();

        $preview = $this->getJson("/v1/invoices/upcoming?subscription={$subscription->id}", $this->h())->assertOk()->json();

        $this->assertStringStartsWith('upcoming_in_', $preview['id']);
        $this->assertSame('upcoming', $preview['billing_reason']);
        $this->assertSame(1700, $preview['total']);
        $this->assertNull($preview['number']);
        $this->assertSame($before, Invoice::query()->count());
        $this->assertSame($events, Event::query()->count());
        $this->assertCount(1, $this->getJson('/v1/invoiceitems?pending=true', $this->h())->json('data'));

        $adhoc = $this->postJson('/v1/invoices/create_preview', ['customer' => $customer->id, 'invoice_items' => [['amount' => 250, 'description' => 'One-off']]], $this->h())->assertOk()->json();
        $this->assertSame(250, $adhoc['total']);
    }

    public function test_draft_delete_releases_items_and_other_accounts_cannot_see_invoices(): void
    {
        $customer = $this->makeCustomer();
        $this->item($customer->id, 900);
        $invoice = $this->draft($customer->id);

        $other = $this->createAccount('Other Co');
        $otherHeaders = $this->apiHeaders(false, $other);
        $this->getJson("/v1/invoices/{$invoice['id']}", $otherHeaders)->assertNotFound();
        $this->postJson("/v1/invoices/{$invoice['id']}/void", [], $otherHeaders)->assertNotFound();

        $this->deleteJson("/v1/invoices/{$invoice['id']}", [], $this->h())->assertOk()->assertJsonPath('deleted', true);
        $this->assertCount(1, $this->getJson('/v1/invoiceitems?pending=true', $this->h())->json('data'));
    }

    public function test_invoice_list_loads_draft_customers_in_one_query(): void
    {
        foreach (range(1, 3) as $i) {
            $this->draft($this->makeCustomer()->id);
        }

        DB::enableQueryLog();
        $this->getJson('/v1/invoices', $this->h())->assertOk()->assertJsonCount(3, 'data');

        $this->assertCount(1, array_filter(DB::getQueryLog(), fn ($q) => preg_match('/from [`"]customers[`"]/', $q['query']) === 1));
    }

    public function test_hosted_page_and_pdf_resolve_through_the_token_only(): void
    {
        $customer = $this->makeCustomer();
        $this->item($customer->id, 4200);
        $draft = $this->draft($customer->id);
        $open = $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->json();
        $path = parse_url($open['hosted_invoice_url'], PHP_URL_PATH);

        $page = $this->get($path)->assertOk()->assertSee('INV-000001')->assertSee('42.00 USD');
        $this->assertSame('noindex, nofollow', $page->headers->get('X-Robots-Tag'));

        $this->get($path.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get('/i/'.str_repeat('a', 64))->assertNotFound();

        $invoice = Invoice::query()->findOrFail($draft['id']);
        $this->travelTo(now()->addDays(40));
        $this->get($path)->assertStatus(410);
        $this->assertNotNull($invoice);
    }

    public function test_hosted_link_expiry_follows_the_customer_test_clock(): void
    {
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => now()->subDays(90)->getTimestamp()], $this->h())->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'clock@example.com', 'test_clock' => $clock], $this->h())->json('id');
        $this->item($customer, 4200);
        $draft = $this->draft($customer);
        $path = parse_url($this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->json('hosted_invoice_url'), PHP_URL_PATH);

        $this->get($path)->assertOk();

        $this->postJson("/v1/test_helpers/test_clocks/{$clock}/advance", ['frozen_time' => now()->subDays(50)->getTimestamp()], $this->h())->assertOk();
        $this->get($path)->assertStatus(410);
    }
}
