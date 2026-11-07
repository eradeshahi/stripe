<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Payments\RefundRecorder;
use App\Billing\Services\InvoiceService;
use App\Filament\Resources\CreditNotes\Pages\ListCreditNotes;
use App\Filament\Resources\CreditNotes\Pages\ViewCreditNote;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CreditNoteScreensTest extends TestCase
{
    private function actAs(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    private function openInvoice(): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
    }

    public function test_admin_creates_and_voids_a_credit_note(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Admin);

        $this->get('/dashboard/credit-notes')->assertOk();

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('createCreditNote', ['amount' => '2.50', 'reason' => 'order_change', 'destination' => 'balance'])
            ->assertHasNoActionErrors();

        $note = CreditNote::query()->firstOrFail();
        $this->assertSame(250, $note->total);
        $this->assertSame(750, $invoice->fresh()->amount_remaining);
        $this->assertDatabaseHas('audit_logs', ['action' => 'credit_note.issued', 'object_id' => $note->id]);

        $this->get("/dashboard/credit-notes/{$note->id}")->assertOk()->assertSee($note->number);

        Livewire::test(ListCreditNotes::class)->assertCanSeeTableRecords([$note]);
        Livewire::test(ViewCreditNote::class, ['record' => $note->id])->callAction('void');

        $this->assertSame('void', $note->fresh()->status);
        $this->assertSame(1000, $invoice->fresh()->amount_remaining);
    }

    public function test_crediting_more_than_the_invoice_is_refused_with_a_notification(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Admin);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('createCreditNote', ['amount' => '99.00', 'destination' => 'balance'])
            ->assertNotified();

        $this->assertSame(0, CreditNote::query()->count());
        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_a_refund_reference_naming_a_recorded_refund_cannot_claim_more_than_it_returned(): void
    {
        $invoice = $this->openInvoice();
        $payment = Payment::create([
            'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id, 'provider' => 'fake', 'provider_reference' => 'prov_cn',
            'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::Succeeded,
        ]);
        app(InvoiceService::class)->markPaid($invoice, $payment);
        $refund = app(RefundRecorder::class)->record($payment, ['reference' => 'bank_re_1', 'amount' => 300]);
        $this->actAs(UserRole::Admin);
        $create = fn (string $amount) => Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('createCreditNote', ['amount' => $amount, 'destination' => 'refund', 'refund_reference' => 'bank_re_1']);

        $create('4.00')->assertNotified("Credit notes cannot claim more of refund {$refund->id} than its amount (300 left to claim).");
        $create('3.00')->assertNotified('Credit note created');
        $create('0.01')->assertNotified("Credit notes cannot claim more of refund {$refund->id} than its amount (0 left to claim).");

        $this->assertSame([[300, 300, 'bank_re_1']], CreditNote::query()->get()->map(fn (CreditNote $n) => [$n->total, $n->post_payment_amount, $n->refunds[0]['reference']])->all());
    }

    public function test_viewer_cannot_create_or_void(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Admin);
        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('createCreditNote', ['amount' => '1.00', 'destination' => 'balance']);
        $note = CreditNote::query()->firstOrFail();

        $this->flushSession();
        $this->actAs(UserRole::Viewer);

        Livewire::test(ListCreditNotes::class)->assertActionHidden('createCreditNote');
        Livewire::test(ViewCreditNote::class, ['record' => $note->id])->assertActionHidden('void');
        $this->assertSame('issued', $note->fresh()->status);
    }
}
