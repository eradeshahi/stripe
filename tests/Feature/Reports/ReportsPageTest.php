<?php

namespace Tests\Feature\Reports;

use App\Billing\Enums\UserRole;
use App\Filament\Pages\Reports;
use App\Filament\Widgets\Reports\FailedPaymentsStats;
use App\Filament\Widgets\Reports\MrrMovementsChart;
use App\Filament\Widgets\Reports\RevenueChart;
use App\Filament\Widgets\Reports\SubscriptionsByStatusChart;
use App\Filament\Widgets\Reports\TopCustomers;
use App\Models\User;
use Livewire\Livewire;

class ReportsPageTest extends ReportsTestCase
{
    private function signIn(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    /** @return array{datasets: list<array<string, mixed>>, labels: list<string>} */
    private function chart(string $widget, array $filters): array
    {
        $component = Livewire::test($widget, ['pageFilters' => $filters])->instance();

        return (fn () => $this->getData())->call($component);
    }

    private function series(array $chart, string $label): array
    {
        return collect($chart['datasets'])->firstWhere('label', $label)['data'];
    }

    public function test_the_reports_page_is_open_to_a_read_only_user_and_links_to_ar_aging(): void
    {
        $this->seedRevenue();
        $this->signIn(UserRole::Viewer);

        $this->get('/dashboard/reports')->assertOk()->assertSee('Reports')->assertSee('AR aging');
        Livewire::test(Reports::class)->assertSuccessful();
    }

    public function test_widgets_follow_the_date_range_and_currency_filters(): void
    {
        $this->seedRevenue();
        $this->signIn(UserRole::Viewer);
        $filters = ['from' => '2026-01-01', 'until' => '2026-02-28', 'currency' => 'usd'];

        $revenue = $this->chart(RevenueChart::class, $filters);
        $this->assertSame(['Jan 2026', 'Feb 2026'], $revenue['labels']);
        $this->assertSame([[35.0, 40.0], [35.0, 32.0]], [$this->series($revenue, 'Gross (USD)'), $this->series($revenue, 'Net')]);
        $this->assertSame([7.0, 0.0], $this->series($this->chart(RevenueChart::class, ['currency' => 'eur'] + $filters), 'Net'));

        $mrr = $this->chart(MrrMovementsChart::class, $filters);
        $this->assertSame([[35.0, 0.0], [0.0, 40.0]], [$this->series($mrr, 'New'), $this->series($mrr, 'Expansion')]);

        $statuses = $this->chart(SubscriptionsByStatusChart::class, $filters);
        $this->assertSame([2, 3], $this->series($statuses, 'Active'));
        $this->assertCount(1, $statuses['datasets']);

        Livewire::test(FailedPaymentsStats::class, ['pageFilters' => $filters])->assertSee('Recovery rate')->assertSee('Invoices in dunning');

        Livewire::test(TopCustomers::class, ['pageFilters' => $filters])
            ->assertSee('Ada Lovelace')->assertSee('42.00 USD')->assertSee('25.00 USD')
            ->assertSeeInOrder(['Ada Lovelace', 'Bob Babbage']);
        Livewire::test(TopCustomers::class, ['pageFilters' => ['from' => '2026-02-01', 'until' => '2026-02-28', 'currency' => 'usd']])
            ->assertSee('32.00 USD')->assertDontSee('Bob Babbage');
        Livewire::test(TopCustomers::class, ['pageFilters' => ['currency' => 'eur', 'from' => '2026-01-01', 'until' => '2026-02-28']])
            ->assertSee('7.00 EUR')->assertDontSee('Ada Lovelace');
    }
}
