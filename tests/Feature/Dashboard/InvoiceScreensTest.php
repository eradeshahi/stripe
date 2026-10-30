<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\UserRole;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceScreensTest extends TestCase
{
    private function actAs(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    private function openInvoice(): Invoice
    {
        return Invoice::query()->where('subscription_id', $this->makeSubscription()->id)->firstOrFail();
    }

    public function test_admin_browses_tabs_and_detail(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Admin);

        $this->get('/dashboard/invoices')->assertOk()->assertSee($invoice->number);
        $this->get("/dashboard/invoices/{$invoice->id}")->assertOk()->assertSee($invoice->number)->assertSee('Payment requests');

        Livewire::test(ListInvoices::class)
            ->set('activeTab', 'past_due')->assertCanNotSeeTableRecords([$invoice])
            ->set('activeTab', 'paid')->assertCanNotSeeTableRecords([$invoice])
            ->set('activeTab', 'open')->assertCanSeeTableRecords([$invoice]);
    }

    public function test_admin_marks_paid_with_a_reference_and_it_is_audited(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Admin);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('markPaid', ['payment_reference' => 'bank-77', 'amount' => '10.00'])
            ->assertHasNoActionErrors();

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame('bank-77', $invoice->last_payment_reference);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.marked_paid', 'object_id' => $invoice->id]);
    }

    public function test_domain_errors_become_notifications_and_leave_the_invoice_alone(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Owner);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('markPaid', ['payment_reference' => 'bank-1', 'amount' => '10.00', 'paid_at' => now()->subDays(30)->toDateTimeString()])
            ->assertNotified();

        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
        $this->assertSame(0, AuditLog::query()->where('action', 'invoice.marked_paid')->count());
    }

    public function test_viewer_cannot_run_mutating_actions(): void
    {
        $invoice = $this->openInvoice();
        $this->actAs(UserRole::Viewer);

        $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id]);

        foreach (['markPaid', 'void', 'markUncollectible', 'paymentFailed', 'createCreditNote'] as $name) {
            $page->assertActionHidden($name);
        }

        $page->assertActionVisible('hostedPage');

        try {
            $page->callAction('void');
        } catch (\Throwable) {
        }

        $this->assertSame(InvoiceStatus::Open, $invoice->fresh()->status);
    }

    public function test_other_accounts_invoices_are_not_reachable(): void
    {
        $other = $this->createAccount('Rival');
        $foreign = $this->inMode(false, fn () => Invoice::query()->where(
            'subscription_id', $this->makeSubscription()->id,
        )->firstOrFail(), $other);

        $this->actAs(UserRole::Admin);
        $this->get("/dashboard/invoices/{$foreign->id}")->assertNotFound();
    }
}
