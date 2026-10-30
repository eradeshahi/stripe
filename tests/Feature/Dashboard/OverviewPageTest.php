<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Filament\Widgets\Overview\MrrTrendChart;
use App\Filament\Widgets\Overview\OverdueInvoices;
use App\Filament\Widgets\Overview\OverviewStats;
use App\Filament\Widgets\Overview\UpcomingRenewals;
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
            $this->actingAs($this->userWithRole($role))->get('/dashboard')->assertOk()->assertSee('Overview');
        }

        Livewire::test(OverviewStats::class)->assertSee('MRR')->assertSee('42.00 USD')->assertSee('Past due');
        Livewire::test(MrrTrendChart::class)->assertOk();
        Livewire::test(UpcomingRenewals::class)->assertCanSeeTableRecords([$subscription]);
        Livewire::test(OverdueInvoices::class)->assertCanSeeTableRecords([$subscription->latestInvoice]);

        auth()->logout();
        $this->flushSession();
        $this->get('/dashboard')->assertRedirect('/dashboard/login');
    }
}
