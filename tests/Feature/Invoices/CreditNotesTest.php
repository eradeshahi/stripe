<?php

namespace Tests\Feature\Invoices;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\ReportingService;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\TaxRate;
use Tests\TestCase;

class CreditNotesTest extends TestCase
{
    /** @return array<string, string> */
    private function h(): array
    {
        return $this->apiHeaders();
    }

    /** @return array<string, mixed> an open invoice with two lines (6000 + 4000) */
    private function openInvoice(array $itemExtra = [], array $invoiceExtra = []): array
    {
        $customer = $this->makeCustomer();

        foreach ([['Seats', 6000, 3], ['Support', 4000, 1]] as [$name, $amount, $quantity]) {
            $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'currency' => 'usd', 'description' => $name, 'unit_amount' => intdiv($amount, $quantity), 'quantity' => $quantity] + $itemExtra, $this->h())->assertOk();
        }

        $draft = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include'] + $invoiceExtra, $this->h())->assertOk()->json();

        return $this->postJson("/v1/invoices/{$draft['id']}/finalize", [], $this->h())->assertOk()->json();
    }

    public function test_pre_payment_credit_note_reduces_amount_due_and_pays_the_invoice_at_zero(): void
    {
        $invoice = $this->openInvoice();
        $seats = $invoice['lines']['data'][0];

        $note = $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'],
            'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $seats['id'], 'quantity' => 1]],
            'reason' => 'order_change',
        ], $this->h())->assertOk()->json();

        $this->assertSame(2000, $note['total']);
        $this->assertSame('pre_payment', $note['type']);
        $this->assertSame('INV-000001-CN-01', $note['number']);
        $this->assertStringContainsString('/cn/', $note['pdf']);

        $after = $this->getJson("/v1/invoices/{$invoice['id']}", $this->h())->json();
        $this->assertSame(8000, $after['amount_remaining']);
        $this->assertSame(2000, $after['pre_payment_credit_notes_amount']);

        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 9000], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'credit_note_amount_exceeds_invoice');
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'lines' => [['invoice_line_item' => $seats['id'], 'quantity' => 3]]], $this->h())->assertStatus(400);

        $rest = $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 8000], $this->h())->assertOk()->json();
        $this->assertSame('INV-000001-CN-02', $rest['number']);
        $this->getJson("/v1/invoices/{$invoice['id']}", $this->h())->assertJsonPath('status', 'paid')->assertJsonPath('amount_paid', 0);

        $this->postJson("/v1/credit_notes/{$rest['id']}/void", [], $this->h())->assertStatus(400)->assertJsonPath('error.code', 'credit_note_not_voidable');
        $this->assertContains('credit_note.created', Event::query()->pluck('type')->all());
    }

    public function test_void_restores_the_amount_due_on_an_open_invoice(): void
    {
        $invoice = $this->openInvoice();
        $note = $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 3000], $this->h())->assertOk()->json();

        $voided = $this->postJson("/v1/credit_notes/{$note['id']}/void", [], $this->h())->assertOk()->json();
        $this->assertSame('void', $voided['status']);
        $this->postJson("/v1/credit_notes/{$note['id']}/void", [], $this->h())->assertOk();

        $this->getJson("/v1/invoices/{$invoice['id']}", $this->h())->assertJsonPath('amount_remaining', 10000)->assertJsonPath('pre_payment_credit_notes_amount', 0);
        $this->assertSame(1, Event::query()->where('type', 'credit_note.voided')->count());
    }

    public function test_post_payment_credit_note_needs_an_exact_allocation_and_credits_the_balance(): void
    {
        $invoice = $this->openInvoice();
        $this->postJson("/v1/invoices/{$invoice['id']}/pay", ['payment_reference' => 'ref-1'], $this->h())->assertOk();

        $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'amount' => 3000], $this->h())
            ->assertStatus(400)->assertJsonPath('error.code', 'credit_note_allocation_mismatch');

        $note = $this->postJson('/v1/credit_notes', [
            'invoice' => $invoice['id'], 'amount' => 3000, 'credit_amount' => 1000, 'refund_amount' => 1500,
            'refund_reference' => 'psp-re-9', 'out_of_band_amount' => 500,
        ], $this->h())->assertOk()->json();

        $this->assertSame('post_payment', $note['type']);
        $this->assertSame('psp-re-9', $note['refunds'][0]['reference']);
        $this->assertNotNull($note['customer_balance_transaction']);

        $customer = $this->getJson("/v1/customers/{$this->getJson("/v1/invoices/{$invoice['id']}", $this->h())->json('customer')}", $this->h())->json();
        $this->assertSame(-1000, $customer['balance']);

        $this->getJson("/v1/invoices/{$invoice['id']}", $this->h())
            ->assertJsonPath('status', 'paid')->assertJsonPath('post_payment_credit_notes_amount', 3000);
    }

    public function test_credit_by_line_follows_discounts_and_tax_and_closes_without_rounding_drift(): void
    {
        $tax = TaxRate::create(['display_name' => 'VAT', 'percentage' => '10', 'inclusive' => false]);
        $coupon = $this->postJson('/v1/coupons', ['percent_off' => 10, 'duration' => 'once'], $this->h())->assertOk()->json();
        $invoice = $this->openInvoice(['tax_rates' => [$tax->id]], ['discounts' => [['coupon' => $coupon['id']]]]);

        $this->assertSame(10000 - 1000 + 900, $invoice['total']);
        $seats = $invoice['lines']['data'][0];

        $preview = $this->getJson('/v1/credit_notes/preview?'.http_build_query([
            'invoice' => $invoice['id'],
            'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $seats['id'], 'quantity' => 1]],
        ]), $this->h())->assertOk()->json();
        $this->assertNull($preview['id']);
        $this->assertSame(2000, $preview['subtotal']);
        $this->assertSame(200, $preview['discount_amount']);
        $this->assertSame(180, $preview['total_taxes'][0]['amount']);
        $this->assertSame(1980, $preview['total']);

        foreach ([1, 1, 1] as $ignored) {
            $this->postJson('/v1/credit_notes', ['invoice' => $invoice['id'], 'lines' => [['invoice_line_item' => $seats['id'], 'quantity' => 1]]], $this->h())->assertOk();
        }

        $this->assertSame(5940, $this->getJson('/v1/credit_notes?invoice='.$invoice['id'], $this->h())->collect('data')->sum('total'));
    }

    public function test_a_reversed_refund_named_by_a_credit_note_becomes_balance_credit_that_leaves_the_invoice_alone_and_revenue_until_consumed(): void
    {
        $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake', 'provider_reference' => 'prov_cn',
            'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        app(InvoiceService::class)->markPaid($invoice, $payment);
        $url = "/v1/payments/{$payment->id}/refunds";
        $byId = $this->postJson($url, ['reference' => 'bank_re_a', 'amount' => 300], $this->h())->assertOk()->json();
        $this->postJson($url, ['reference' => 'bank_re_b', 'amount' => 200], $this->h())->assertOk();
        $named = $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 300, 'refunds' => [['refund' => $byId['id'], 'amount_refunded' => 300]]], $this->h())->assertOk()->json();
        $other = $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 200, 'refund_amount' => 200, 'refund_reference' => 'bank_re_b'], $this->h())->assertOk()->json();
        $revenue = function (): array {
            $row = collect(app(ReportingService::class)->revenueByMonth(now()->subDay()->toImmutable(), now()->addDay()->toImmutable(), 'usd'))->sole();

            return [$row['gross'], $row['refunds'], $row['credit_notes'], $row['net']];
        };
        $this->assertSame([1000, 0, 500, 500], $revenue());

        $this->postJson("{$url}/{$byId['id']}", ['status' => 'failed'], $this->h())->assertOk();
        $this->postJson("{$url}/{$byId['id']}", ['status' => 'failed'], $this->h())->assertOk();

        $note = $this->getJson("/v1/credit_notes/{$named['id']}", $this->h())->assertJsonPath('total', 300)->assertJsonPath('post_payment_amount', 300)
            ->assertJsonPath('credit_amount', 300)->assertJsonPath('refunds.0.status', 'reversed')->json();
        $this->assertDatabaseHas('customer_balance_transactions', ['id' => $note['customer_balance_transaction'], 'amount' => -300, 'type' => 'credit_note', 'credit_note_id' => $named['id']]);
        $this->getJson("/v1/customers/{$invoice->customer_id}", $this->h())->assertJsonPath('balance', -300);
        $this->getJson("/v1/credit_notes/{$other['id']}", $this->h())->assertJsonPath('credit_amount', 0)->assertJsonPath('refunds.0.status', 'recorded');
        $this->assertEquals(['credit_amount' => 0, 'refunds' => $named['refunds'], 'customer_balance_transaction' => null],
            Event::query()->where('type', 'credit_note.updated')->sole()->previous_attributes);

        $invoice->refresh();
        $this->assertSame(['paid', 1000, 0, 500], [$invoice->status->value, $invoice->amount_paid, $invoice->amount_remaining, $invoice->post_payment_credit_notes_amount]);
        // The 300 are balance credit now: not revenue lost until a later invoice consumes them.
        $this->assertSame([1000, 0, 200, 800], $revenue());
    }

    public function test_named_refunds_must_return_this_invoices_money_and_are_never_claimed_beyond_their_amount(): void
    {
        $paidWith = function (string $reference): array {
            $invoice = Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
            $payment = Payment::create([
                'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake', 'provider_reference' => $reference,
                'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
            ]);
            app(InvoiceService::class)->markPaid($invoice, $payment);

            return [$invoice, "/v1/payments/{$payment->id}/refunds"];
        };
        [$invoice, $url] = $paidWith('prov_a');
        [$other, $otherUrl] = $paidWith('prov_b');
        $refund = $this->postJson($url, ['reference' => 'bank_re_1', 'amount' => 400], $this->h())->assertOk()->json();
        $failed = $this->postJson($url, ['reference' => 'bank_re_2', 'amount' => 100, 'status' => 'pending'], $this->h())->assertOk()->json();
        $this->postJson("{$url}/{$failed['id']}", ['status' => 'failed'], $this->h())->assertOk();
        $foreign = $this->postJson($otherUrl, ['reference' => 'bank_re_3', 'amount' => 300], $this->h())->assertOk()->json();
        $note = fn (int $amount, array $refunds) => $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => $amount, 'refunds' => $refunds], $this->h());
        [$liveInvoice] = $this->inMode(true, fn () => $paidWith('prov_live'));

        $note(100, [['refund' => 're_missing', 'amount_refunded' => 100]])->assertStatus(400)
            ->assertJsonPath('error.code', 'resource_missing')->assertJsonPath('error.param', 'refunds.0.refund');
        $note(300, [['refund' => $foreign['id'], 'amount_refunded' => 300]])->assertStatus(400)->assertJsonPath('error.code', 'credit_note_refund_not_on_invoice');
        $note(100, [['refund' => 'bank_re_2', 'amount_refunded' => 100]])->assertStatus(400)->assertJsonPath('error.code', 'credit_note_refund_not_creditable');
        $this->getJson('/v1/credit_notes/preview?'.http_build_query(['invoice' => $invoice->id, 'amount' => 500, 'refunds' => [['refund' => $refund['id'], 'amount_refunded' => 500]]]), $this->h())
            ->assertStatus(400)->assertJsonPath('error.code', 'credit_note_refund_exceeds_refund');
        $this->postJson('/v1/credit_notes', ['invoice' => $liveInvoice->id, 'amount' => 100, 'refunds' => [['refund' => $refund['id'], 'amount_refunded' => 100]]], $this->apiHeaders(true))
            ->assertStatus(400)->assertJsonPath('error.code', 'resource_missing');

        // 250 by id now, then 150 by its reference: the 400 are claimed, a third claim of 1 is refused, also as refund_reference.
        $note(250, [['refund' => $refund['id'], 'amount_refunded' => 250]])->assertOk();
        $note(200, [['refund' => 'bank_re_1', 'amount_refunded' => 150], ['refund' => 'bank_re_1', 'amount_refunded' => 50]])->assertStatus(400)
            ->assertJsonPath('error.code', 'credit_note_refund_exceeds_refund')->assertJsonPath('error.message', "Credit notes cannot claim more of refund {$refund['id']} than its amount (150 left to claim).");
        $note(150, [['refund' => 'bank_re_1', 'amount_refunded' => 150]])->assertOk();
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 1, 'refund_amount' => 1, 'refund_reference' => $refund['id']], $this->h())
            ->assertStatus(400)->assertJsonPath('error.param', 'refund_reference');
        // A refund made outside billing is still a free reference.
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 100, 'refund_amount' => 100, 'refund_reference' => 'cash_back_9'], $this->h())->assertOk();

        // A pending refund can be named; when it fails instead, its share becomes balance credit as for a reversed one.
        $pending = $this->postJson($url, ['reference' => 'bank_re_4', 'amount' => 100, 'status' => 'pending'], $this->h())->assertOk()->json();
        $named = $note(100, [['refund' => $pending['id'], 'amount_refunded' => 100]])->assertOk()->json();
        $this->postJson("{$url}/{$pending['id']}", ['status' => 'canceled'], $this->h())->assertOk();
        $this->getJson("/v1/credit_notes/{$named['id']}", $this->h())->assertJsonPath('credit_amount', 100)->assertJsonPath('refunds.0.status', 'reversed');
        $this->getJson("/v1/customers/{$invoice->customer_id}", $this->h())->assertJsonPath('balance', -100);

        $this->assertSame(4, $invoice->creditNotes()->count());
        $this->assertSame(0, $other->creditNotes()->count());
    }
}
