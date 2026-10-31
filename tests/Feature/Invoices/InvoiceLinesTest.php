<?php

namespace Tests\Feature\Invoices;

use App\Models\Event;
use App\Models\InvoiceItem;
use App\Models\TaxRate;
use Tests\TestCase;

class InvoiceLinesTest extends TestCase
{
    /** @return array<string, string> */
    private function h(): array
    {
        return $this->apiHeaders();
    }

    /** @return array<string, mixed> */
    private function draft(string $customer): array
    {
        $this->postJson('/v1/invoiceitems', ['customer' => $customer, 'amount' => 1000, 'currency' => 'usd', 'description' => 'Setup'], $this->h())->assertOk();

        return $this->postJson('/v1/invoices', ['customer' => $customer, 'pending_invoice_items_behavior' => 'include'], $this->h())->assertOk()->json();
    }

    /** @return list<string> */
    private function eventTypes(): array
    {
        return Event::query()->orderBy('id')->pluck('type')->all();
    }

    public function test_lines_can_be_added_updated_and_removed_while_totals_follow(): void
    {
        $customer = $this->makeCustomer();
        $tax = TaxRate::create(['display_name' => 'VAT', 'percentage' => '10', 'inclusive' => false]);
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 50, 'duration' => 'once'], $this->h())->assertOk()->json();
        $draft = $this->draft($customer->id);
        $first = $draft['lines']['data'][0]['id'];

        $added = $this->postJson("/v1/invoices/{$draft['id']}/add_lines", ['lines' => [
            ['description' => 'Training', 'unit_amount' => 500, 'quantity' => 4, 'metadata' => ['k' => 'v']],
            ['amount' => 300, 'description' => 'Fee'],
        ]], $this->h())->assertOk()->json();

        $this->assertCount(3, $added['lines']['data']);
        $this->assertSame(3300, $added['total']);

        $line = $this->postJson("/v1/invoices/{$draft['id']}/lines/{$first}", [
            'description' => 'Setup v2', 'quantity' => 2, 'tax_rates' => [$tax->id], 'discounts' => [['coupon' => $coupon['id']]],
            'metadata' => ['a' => '1'], 'period' => ['start' => 1700000000, 'end' => 1700086400],
        ], $this->h())->assertOk()->json();

        $this->assertSame('line_item', $line['object']);
        $this->assertSame('Setup v2', $line['description']);
        $this->assertSame(2, $line['quantity']);
        $this->assertSame(1000, $line['unit_amount']);
        $this->assertSame(1700086400, $line['period']['end']);
        $this->assertCount(1, $line['discounts']);

        $invoice = $this->getJson("/v1/invoices/{$draft['id']}", $this->h())->json();
        $this->assertSame(2000 + 2000 + 300, $invoice['subtotal']);
        $this->assertSame(1000, $invoice['total_discount_amount']);
        $this->assertSame(100, $invoice['total_taxes'][0]['amount']);
        $this->assertSame(4300 - 1000 + 100, $invoice['total']);

        $fee = collect($added['lines']['data'])->firstWhere('description', 'Fee')['id'];
        $this->postJson("/v1/invoices/{$draft['id']}/update_lines", ['lines' => [['id' => $fee, 'amount' => 400, 'discountable' => false]]], $this->h())->assertOk();

        $afterRemove = $this->postJson("/v1/invoices/{$draft['id']}/remove_lines", ['lines' => [['id' => $fee], ['id' => $first, 'behavior' => 'unassign']]], $this->h())->assertOk()->json();
        $this->assertCount(1, $afterRemove['lines']['data']);
        $this->assertSame(2000, $afterRemove['total']);
        $this->assertSame(1, InvoiceItem::query()->whereNull('invoice_id')->count());

        $types = $this->eventTypes();
        $this->assertSame(2, collect($types)->filter(fn ($t) => $t === 'invoiceitem.created')->count() - 1);
        $this->assertContains('invoice.updated', $types);
        $this->assertContains('invoiceitem.updated', $types);
        $this->assertContains('invoiceitem.deleted', $types);
    }

    public function test_a_pending_item_can_be_attached_and_foreign_or_unknown_lines_are_rejected(): void
    {
        $customer = $this->makeCustomer();
        $draft = $this->draft($customer->id);
        $pending = $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 700, 'currency' => 'usd'], $this->h())->assertOk()->json();

        $attached = $this->postJson("/v1/invoices/{$draft['id']}/add_lines", ['lines' => [['invoice_item' => $pending['id']]]], $this->h())->assertOk()->json();
        $this->assertSame(1700, $attached['total']);
        $this->assertSame($draft['id'], $this->getJson("/v1/invoiceitems/{$pending['id']}", $this->h())->json('invoice'));

        $this->postJson("/v1/invoices/{$draft['id']}/lines/il_missing", ['amount' => 1], $this->h())->assertStatus(404);
        $this->postJson("/v1/invoices/{$draft['id']}/update_lines", ['lines' => [['id' => 'il_missing', 'amount' => 1]]], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');
        $this->postJson("/v1/invoices/{$draft['id']}/add_lines", ['lines' => [['amount' => 1, 'bogus' => 1]]], $this->h())->assertStatus(400);
        $this->postJson("/v1/invoices/{$draft['id']}/add_lines", ['lines' => []], $this->h())->assertStatus(400);

        $other = $this->createAccount('Other Co');
        $this->postJson("/v1/invoices/{$draft['id']}/add_lines", ['lines' => [['amount' => 1]]], $this->apiHeaders(account: $other))->assertStatus(404);
    }

    public function test_finalized_invoices_reject_every_line_edit(): void
    {
        $customer = $this->makeCustomer();
        $draft = $this->draft($customer->id);
        $line = $draft['lines']['data'][0]['id'];
        $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->assertOk();

        foreach ([
            ["/v1/invoices/{$draft['id']}/lines/{$line}", ['amount' => 5]],
            ["/v1/invoices/{$draft['id']}/add_lines", ['lines' => [['amount' => 5]]]],
            ["/v1/invoices/{$draft['id']}/update_lines", ['lines' => [['id' => $line, 'amount' => 5]]]],
            ["/v1/invoices/{$draft['id']}/remove_lines", ['lines' => [['id' => $line]]]],
        ] as [$url, $body]) {
            $this->postJson($url, $body, $this->h())->assertStatus(400)->assertJsonPath('error.code', 'invoice_not_editable');
        }

        $this->assertSame(1000, $this->getJson("/v1/invoices/{$draft['id']}", $this->h())->json('total'));
    }

    public function test_invoice_payments_are_listed_per_invoice(): void
    {
        $customer = $this->makeCustomer();
        $draft = $this->draft($customer->id);
        $other = $this->draft($customer->id);
        $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->assertOk();
        $this->postJson("/v1/invoices/{$draft['id']}/pay", ['payment_reference' => 'bank-1'], $this->h())->assertOk();

        $list = $this->getJson("/v1/invoice_payments?invoice={$draft['id']}", $this->h())->assertOk()->json();
        $this->assertSame('list', $list['object']);
        $this->assertCount(1, $list['data']);
        $this->assertSame('invoice_payment', $list['data'][0]['object']);
        $this->assertSame(1000, $list['data'][0]['amount_paid']);

        $this->assertSame([], $this->getJson("/v1/invoice_payments?invoice={$other['id']}", $this->h())->json('data'));
        $this->getJson('/v1/invoice_payments?status=bogus', $this->h())->assertStatus(400);
        $this->getJson("/v1/invoice_payments/{$list['data'][0]['id']}", $this->h())->assertOk();
    }
}
