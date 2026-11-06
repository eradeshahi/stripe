<?php

namespace Tests\Feature\PricingTax;

use App\Billing\Enums\UserRole;
use App\Filament\Pages\TaxSettingsPage;
use App\Filament\Resources\TaxRegistrations\Pages\ManageTaxRegistrations;
use App\Filament\Resources\TaxRules\Pages\ManageTaxRules;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\TaxSettings;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class TaxDashboardTest extends TestCase
{
    private function loginAs(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_tax_rules_are_maintained_in_the_dashboard(): void
    {
        $this->loginAs(UserRole::Admin);
        $this->get('/dashboard/tax-rules')->assertOk();

        Livewire::test(ManageTaxRules::class)
            ->mountAction('create')
            ->fillForm(['country' => 'ir', 'display_name' => 'VAT', 'percentage' => '10', 'tax_type' => 'vat'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $rule = TaxRule::query()->firstOrFail();
        $this->assertSame(['IR', 'VAT', '10.0000', true], [$rule->country, $rule->display_name, (string) $rule->percentage, $rule->active]);

        // One active rule per country and state.
        Livewire::test(ManageTaxRules::class)
            ->mountAction('create')
            ->fillForm(['country' => 'IR', 'display_name' => 'Other', 'percentage' => '5'])
            ->callMountedAction();
        $this->assertSame(1, TaxRule::query()->count());

        $page = Livewire::test(ManageTaxRules::class)
            ->callTableAction('edit', $rule, ['country' => 'IR', 'display_name' => 'Iran VAT', 'percentage' => '12.5']);
        $this->assertSame(['Iran VAT', '12.5000'], [$rule->fresh()->display_name, (string) $rule->fresh()->percentage]);

        $page->callTableAction('toggle', $rule);
        $this->assertFalse($rule->fresh()->active);

        $page->callTableAction('delete', $rule);
        $this->assertSame(0, TaxRule::query()->count());
    }

    public function test_registrations_and_settings_are_edited_by_admins_only(): void
    {
        $this->loginAs(UserRole::Admin);
        $this->get('/dashboard/tax-registrations')->assertOk();
        $this->get('/dashboard/tax-settings')->assertOk();

        Livewire::test(ManageTaxRegistrations::class)
            ->mountAction('create')
            ->fillForm(['country' => 'ir', 'active_from' => now()->subDay()->toDateTimeString()])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $registration = TaxRegistration::query()->firstOrFail();
        $this->assertSame(['IR', 'active'], [$registration->country, $registration->status()]);

        Livewire::test(ManageTaxRegistrations::class)->callTableAction('expire', $registration);
        $this->assertSame('expired', $registration->fresh()->status());

        Livewire::test(TaxSettingsPage::class)
            ->fillForm(['tax_behavior' => 'inclusive', 'address' => ['country' => 'ir', 'city' => 'Tehran']])
            ->call('save')
            ->assertHasNoFormErrors();
        $settings = TaxSettings::current();
        $this->assertSame(['inclusive', 'IR', 'Tehran'], [$settings->default_tax_behavior, $settings->head_office['address']['country'], $settings->head_office['address']['city']]);

        $this->flushSession();
        $this->loginAs(UserRole::Viewer);
        Livewire::test(ManageTaxRules::class)->assertActionHidden('create');
        Livewire::test(ManageTaxRegistrations::class)->assertActionHidden('create');
    }
}
