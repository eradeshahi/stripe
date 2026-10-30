<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\UserRole;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\InvoiceItems\Pages\ManageInvoiceItems;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceDraftingTest extends TestCase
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

    private function draftFor(Customer $customer): Invoice
    {
        Livewire::test(ListInvoices::class)
            ->callAction('createInvoice', [
                'customer' => $customer->id, 'collection_method' => 'send_invoice', 'days_until_due' => 14,
                'description' => 'Consulting', 'pending_invoice_items_behavior' => 'exclude',
            ])
            ->assertHasNoActionErrors();

        return Invoice::query()->where('customer_id', $customer->id)->latest('created_at')->firstOrFail();
    }

    public function test_admin_drafts_an_invoice_adds_a_line_and_finalizes_it(): void
    {
        $customer = $this->makeCustomer();
        $this->actAs(UserRole::Admin);

        $invoice = $this->draftFor($customer);
        $this->assertSame(InvoiceStatus::Draft, $invoice->status);
        $this->assertSame(14, $invoice->days_until_due);
        $this->assertDatabaseHas('events', ['type' => 'invoice.created', 'object_id' => $invoice->id]);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('addLine', ['kind' => 'custom', 'description' => 'Workshop', 'unit_amount' => '25.00', 'quantity' => 2])
            ->assertHasNoActionErrors();

        $invoice->refresh();
        $this->assertSame(5000, $invoice->total);
        $this->assertSame(1, $invoice->lines()->count());

        $line = $invoice->lines()->firstOrFail();

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('editLine', ['line' => $line->id, 'description' => 'Workshop', 'quantity' => 3, 'unit_amount' => '25.00', 'tax_rates' => []])
            ->callAction('finalize');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Open, $invoice->status);
        $this->assertSame(7500, $invoice->total);
    }

    public function test_a_price_line_and_a_pending_item_can_be_added(): void
    {
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['type' => 'one_time', 'recurring_interval' => null, 'recurring_interval_count' => null, 'usage_type' => null, 'unit_amount' => 1500]);
        $this->actAs(UserRole::Admin);

        Livewire::test(ManageInvoiceItems::class)
            ->callAction('createInvoiceItem', ['customer' => $customer->id, 'kind' => 'custom', 'description' => 'Setup fee', 'unit_amount' => '40.00', 'quantity' => 1])
            ->assertHasNoActionErrors();

        $item = InvoiceItem::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertNull($item->invoice_id);
        $this->assertSame(4000, $item->amount);

        $invoice = $this->draftFor($customer);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('addLine', ['kind' => 'price', 'price' => $price->id, 'quantity' => 2])
            ->callAction('addLine', ['pending_item' => $item->id]);

        $this->assertSame(7000, $invoice->fresh()->total);
        $this->assertSame($invoice->id, $item->fresh()->invoice_id);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('removeLine', ['lines' => [$invoice->lines()->where('invoice_item_id', $item->id)->value('id')], 'keep_pending' => true]);

        $this->assertSame(3000, $invoice->fresh()->total);
        $this->assertNull($item->fresh()->invoice_id);

        Livewire::test(ManageInvoiceItems::class)->assertCanSeeTableRecords([$item->fresh()])
            ->callTableAction('delete', $item->fresh());
        $this->assertNull(InvoiceItem::query()->find($item->id));
    }

    public function test_deleting_a_draft_records_the_event_and_removes_it(): void
    {
        $customer = $this->makeCustomer();
        $this->actAs(UserRole::Owner);
        $invoice = $this->draftFor($customer);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->callAction('deleteDraft');

        $this->assertNull(Invoice::query()->find($invoice->id));
        $this->assertDatabaseHas('events', ['type' => 'invoice.deleted', 'object_id' => $invoice->id]);
    }

    public function test_editing_is_refused_once_the_invoice_is_open(): void
    {
        $customer = $this->makeCustomer();
        $this->actAs(UserRole::Admin);
        $invoice = $this->draftFor($customer);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->callAction('addLine', ['kind' => 'custom', 'description' => 'Fee', 'unit_amount' => '10.00', 'quantity' => 1])
            ->callAction('finalize');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Open, $invoice->status);

        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->assertActionHidden('addLine')->assertActionHidden('editLine')->assertActionHidden('removeLine')->assertActionHidden('deleteDraft');

        $this->assertSame(1000, $invoice->fresh()->total);
    }

    public function test_customer_page_creates_a_draft_for_that_customer_and_viewers_cannot(): void
    {
        $customer = $this->makeCustomer();
        $this->actAs(UserRole::Admin);

        Livewire::test(InvoicesRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->callAction(TestAction::make('createInvoice')->table(), ['collection_method' => 'charge_automatically', 'pending_invoice_items_behavior' => 'exclude'])
            ->assertHasNoActionErrors();

        $this->assertSame(1, Invoice::query()->where('customer_id', $customer->id)->where('status', InvoiceStatus::Draft)->count());

        auth()->logout();
        $this->actAs(UserRole::Viewer);
        Livewire::test(ListInvoices::class)->assertActionHidden('createInvoice');
        Livewire::test(ManageInvoiceItems::class)->assertActionHidden('createInvoiceItem');
    }
}
