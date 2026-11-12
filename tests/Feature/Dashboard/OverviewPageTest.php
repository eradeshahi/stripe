<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Filament\Widgets\Overview\MrrTrendChart;
use App\Filament\Widgets\Overview\OverdueInvoices;
use App\Filament\Widgets\Overview\OverviewStats;
use App\Filament\Widgets\Overview\PastDueSubscriptions;
use App\Filament\Widgets\Overview\PaymentsNeedingAttention;
use App\Filament\Widgets\Overview\TodayStats;
use App\Filament\Widgets\Overview\UpcomingRenewals;
use App\Models\Payment;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class OverviewPageTest extends TestCase
{
    private function userWithRole(UserRole $role): User
    {
        return User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
    }

    public function test_overview_loads_for_admin_and_viewer_and_shows_account_metrics(): void
    {
        $subscription = $this->makeSubscription(null, $this->makePrice(['unit_amount' => 4200]));
        $subscription->latestInvoice->update(['due_date' => now()->subDay()]);
        $subscription->update(['current_period_end' => now()->addDays(2)]);
        $this->inMode(false, fn () => $this->makeSubscription(), $this->createAccount('Rival'));

        foreach ([UserRole::Admin, UserRole::Viewer] as $role) {
            $this->flushSession();
            $this->actingAs($this->userWithRole($role))->get('/dashboard')->assertOk()->assertSee('Home');
        }

        Livewire::test(OverviewStats::class)->assertSee('MRR')->assertSee('42.00 USD')->assertSee('Past due');
        Livewire::test(MrrTrendChart::class)->assertOk();
        Livewire::test(UpcomingRenewals::class)->assertCanSeeTableRecords([$subscription]);
        Livewire::test(OverdueInvoices::class)->assertCanSeeTableRecords([$subscription->latestInvoice]);

        auth()->logout();
        $this->flushSession();
        $this->get('/dashboard')->assertRedirect('/dashboard/login');
    }

    public function test_home_shows_today_then_what_needs_attention_under_stripe_style_navigation(): void
    {
        $paid = $this->makeSubscription(null, $this->makePrice(['unit_amount' => 4200]));
        $paid->latestInvoice->update(['status' => InvoiceStatus::Paid, 'paid_at' => now(), 'amount_paid' => 4200, 'amount_remaining' => 0]);
        $pastDue = $this->makeSubscription();
        $pastDue->update(['status' => SubscriptionStatus::PastDue]);
        $waiting = Payment::create(['invoice_id' => $pastDue->latestInvoice->id, 'customer_id' => $pastDue->customer_id, 'provider' => 'fake',
            'provider_reference' => 'ref_3ds', 'amount' => 1000, 'currency' => 'usd', 'status' => PaymentStatus::RequiresAction]);
        $this->actingAs($this->userWithRole(UserRole::Owner));

        $this->get('/dashboard')->assertOk()->assertSeeInOrder([
            'Home', 'Payments', 'Customers', 'Product catalog', 'Products', 'Billing', 'Subscriptions', 'Invoices', 'Quotes', 'Credit notes',
            'Coupons', 'Payment links', 'Pricing tables', 'Reports', 'Developers', 'API keys', 'Webhooks', 'Events', 'Logs', 'Settings',
        ]);

        Livewire::test(TodayStats::class)->assertSee(['Today', 'Gross volume', '42.00 USD', 'New customers']);
        Livewire::test(PastDueSubscriptions::class)->assertCanSeeTableRecords([$pastDue])->assertCanNotSeeTableRecords([$paid]);
        Livewire::test(PaymentsNeedingAttention::class)->assertCanSeeTableRecords([$waiting]);
    }
}
