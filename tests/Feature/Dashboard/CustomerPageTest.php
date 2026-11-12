<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Services\CreditGrantService;
use App\Billing\Services\CustomerBalanceService;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\EventsRelationManager;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Payment;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerPageTest extends TestCase
{
    private function signIn(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    private function customerWithHistory(): Customer
    {
        $customer = $this->makeCustomer([
            'currency' => 'usd', 'phone' => '+15550100', 'preferred_locales' => ['en-US'], 'metadata' => ['tier' => 'gold-tier'],
            'address' => ['line1' => '1 Market St', 'city' => 'Springfield', 'country' => 'US'],
            'shipping' => ['name' => 'Jenny Dock', 'address' => ['line1' => '9 Pier Rd', 'country' => 'US']],
        ]);
        $headers = $this->apiHeaders();
        $price = $this->makePrice(['product' => $this->makeProduct(['name' => 'Gold plan']), 'unit_amount' => 4200]);
        $invoice = $this->makeSubscription($customer, $price)->latestInvoice;

        Payment::create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'provider' => 'fake', 'provider_reference' => 'ref_page',
            'amount' => 4200, 'currency' => 'usd', 'status' => PaymentStatus::Failed, 'failure_message' => 'Card declined']);
        $this->makePaymentMethod($customer, ['provider_reference' => 'tok_page']);
        $this->postJson('/v1/quotes', ['customer' => $customer->id, 'line_items' => [['price' => $price->id, 'quantity' => 2]]], $headers)->assertOk();
        $this->postJson('/v1/credit_notes', ['invoice' => $invoice->id, 'amount' => 250], $headers)->assertOk();
        $this->postJson("/v1/customers/{$customer->id}/tax_ids", ['type' => 'gb_vat', 'value' => 'GB123456789'], $headers)->assertOk();
        app(CustomerBalanceService::class)->apply($customer, -500, CustomerBalanceService::ADJUSTMENT, 'usd', ['description' => 'Goodwill credit']);
        app(CreditGrantService::class)->create($customer, ['name' => 'Launch credit', 'amount' => 3000, 'currency' => 'usd', 'category' => 'promotional']);

        return $customer->fresh();
    }

    public function test_the_customer_page_shows_every_section_and_the_details_panel(): void
    {
        $customer = $this->customerWithHistory();
        $this->signIn(UserRole::Admin);
        Livewire::withoutLazyLoading();

        $this->get("/dashboard/customers/{$customer->id}")->assertOk()
            ->assertSee(['Test mode', 'Create invoice', 'Create subscription', 'More'])
            ->assertSeeInOrder(['Subscriptions', 'Payments', 'Payment methods', 'Upcoming invoice', 'Invoices', 'Quotes', 'Credit notes',
                'Balance transactions', 'Credit grants', 'Entitlements', 'Events and logs'])
            ->assertSee(['Gold plan', 'Card declined', 'External token', 'Goodwill credit', 'Launch credit', 'Amount due after customer balance'])
            ->assertSee([$customer->id, '+15550100', '1 Market St', 'Springfield', 'Jenny Dock', '9 Pier Rd', 'en-US', 'GB123456789', 'gold-tier']);
    }

    public function test_events_cover_the_customer_and_its_objects_and_link_to_the_event(): void
    {
        $customer = $this->customerWithHistory();
        $other = $this->makeCustomer(['email' => 'other@example.com']);
        $this->signIn(UserRole::Viewer);

        $own = Event::query()->whereIn('type', ['customer.created', 'invoice.created', 'quote.created', 'credit_note.created', 'customer.tax_id.created'])->get()
            ->filter(fn (Event $e) => $e->object_id !== $other->id);
        $this->assertGreaterThanOrEqual(4, $own->count());

        Livewire::test(EventsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->assertCanSeeTableRecords($own)
            ->assertCanNotSeeTableRecords(Event::query()->where('object_id', $other->id)->get());

        $this->assertStringContainsString('tableActionRecord='.$own->first()->id, EventsRelationManager::eventUrl($own->first()));
    }

    public function test_viewers_see_the_page_without_write_actions(): void
    {
        $customer = $this->customerWithHistory();
        $this->signIn(UserRole::Viewer);
        Livewire::withoutLazyLoading();

        $this->get("/dashboard/customers/{$customer->id}")->assertOk()->assertSee('Payment methods')
            ->assertDontSee(['Create invoice', 'Create subscription', 'New invoice', 'Grant credit', 'Set default']);

        $page = Livewire::test(ViewCustomer::class, ['record' => $customer->id])->assertOk();
        foreach (['createInvoice', 'createSubscription', 'edit', 'adjustBalance', 'applyCoupon', 'createQuote', 'delete'] as $action) {
            $page->assertActionHidden($action);
        }
    }

    public function test_the_customer_page_renders_in_persian(): void
    {
        $customer = $this->customerWithHistory();
        $this->billingAccount()->update(['locale' => 'fa']);
        $this->signIn(UserRole::Owner);
        Livewire::withoutLazyLoading();

        $this->get("/dashboard/customers/{$customer->id}")->assertOk()->assertSee('dir="rtl"', false)
            ->assertSee(['اشتراک‌ها', 'روش‌های پرداخت', 'رویدادها و لاگ‌ها', 'شناسه مشتری', 'حالت آزمایشی'])
            ->assertDontSee(['Events and logs', 'Customer since', 'Upcoming invoice']);
    }
}
