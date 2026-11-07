<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Services\PortalConfigurationService;
use App\Filament\Pages\AccountSettingsPage;
use App\Filament\Pages\BillingSettingsPage;
use App\Filament\Resources\CheckoutSessions\Pages\ManageCheckoutSessions;
use App\Filament\Resources\PortalConfigurations\Pages\ManagePortalConfigurations;
use App\Filament\Support\Currencies;
use App\Models\BillingPortalConfiguration;
use App\Models\BillingSettings;
use App\Models\CheckoutSession;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsPagesTest extends TestCase
{
    private function signIn(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);

        $this->actingAs($user);

        return $user;
    }

    public function test_admin_edits_billing_settings_through_the_service(): void
    {
        $this->signIn(UserRole::Admin);

        $this->get('/dashboard/billing-settings')->assertOk()->assertSee('Grace window');

        Livewire::test(BillingSettingsPage::class)
            ->assertFormSet(['renewal_grace_hours' => 24, 'dunning_retry_days' => ['1', '3', '5', '7']])
            ->fillForm([
                'renewal_grace_hours' => 36, 'payment_request_interval_hours' => 12, 'dunning_retry_days' => ['2', '4'],
                'dunning_max_days' => 10, 'final_action' => 'unpaid', 'invoice_prefix' => 'ACME',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = BillingSettings::current();
        $this->assertSame([36, 12, [2, 4], 10, 'unpaid', 'ACME'], [
            $settings->renewal_grace_hours, $settings->payment_request_interval_hours, $settings->dunning_retry_days,
            $settings->dunning_max_days, $settings->final_action, $settings->invoice_prefix,
        ]);

        Livewire::test(BillingSettingsPage::class)
            ->fillForm(['renewal_grace_hours' => 6, 'payment_request_interval_hours' => 12])
            ->call('save')
            ->assertHasFormErrors(['payment_request_interval_hours']);
        $this->assertSame(36, BillingSettings::current()->renewal_grace_hours);
    }

    public function test_viewer_cannot_save_billing_settings(): void
    {
        $this->signIn(UserRole::Viewer);

        $this->get('/dashboard/billing-settings')->assertOk();

        Livewire::test(BillingSettingsPage::class)
            ->fillForm(['renewal_grace_hours' => 48])
            ->call('save')
            ->assertForbidden();
        $this->assertSame(24, BillingSettings::current()->renewal_grace_hours);
    }

    public function test_portal_configuration_is_edited_by_admins_only(): void
    {
        $config = app(PortalConfigurationService::class)->default();
        $this->signIn(UserRole::Admin);

        $this->get('/dashboard/portal-configurations')->assertOk()->assertSee('Default configuration');

        $page = Livewire::test(ManagePortalConfigurations::class)
            ->callTableAction('edit', $config, [
                'name' => 'Self service',
                'features' => ['subscription_cancel' => ['enabled' => true, 'mode' => 'immediately', 'proration_behavior' => 'none']],
            ]);

        $fresh = BillingPortalConfiguration::query()->findOrFail($config->id);
        $this->assertSame('Self service', $fresh->name);
        $this->assertTrue($fresh->featureEnabled('subscription_cancel'));
        $this->assertSame('immediately', $fresh->feature('subscription_cancel')['mode']);
        $this->assertTrue($fresh->featureEnabled('invoice_history'));

        $page->callTableAction('edit', $config, ['active' => false]);
        $this->assertTrue(BillingPortalConfiguration::query()->findOrFail($config->id)->active);

        $this->signIn(UserRole::Developer);
        Livewire::test(ManagePortalConfigurations::class)->assertTableActionHidden('edit', $config);
    }

    public function test_checkout_sessions_list_and_expire(): void
    {
        $session = CheckoutSession::create([
            'secret' => 'tok', 'secret_hash' => hash('sha256', 'tok'), 'success_url' => 'https://example.com/ok',
            'currency' => 'usd', 'expires_at' => now()->addHour(), 'customer_email' => 'buyer@example.com',
        ]);
        $this->signIn(UserRole::Admin);

        $this->get('/dashboard/checkout-sessions')->assertOk();

        Livewire::test(ManageCheckoutSessions::class)
            ->assertCanSeeTableRecords([$session])
            ->callTableAction('expire', $session);
        $this->assertSame('expired', $session->fresh()->status);

        $viewerSession = CheckoutSession::create([
            'secret' => 'tok2', 'secret_hash' => hash('sha256', 'tok2'), 'success_url' => 'https://example.com/ok',
            'currency' => 'usd', 'expires_at' => now()->addHour(),
        ]);
        $this->signIn(UserRole::Viewer);
        Livewire::test(ManageCheckoutSessions::class)->assertTableActionHidden('expire', $viewerSession);
    }

    public function test_account_page_stores_the_default_currency_only_when_chosen_and_checks_the_country_list(): void
    {
        $this->signIn(UserRole::Owner);
        $account = $this->billingAccount();
        config(['billing.default_currency' => 'eur']);

        Livewire::test(AccountSettingsPage::class)->assertFormSet(['default_currency' => 'eur'])
            ->fillForm(['name' => 'Acme 2', 'country' => 'IR'])->call('save')->assertHasNoFormErrors();
        $account->refresh();
        $this->assertSame(['IR', false], [$account->country, isset($account->settings['default_currency'])]);

        config(['billing.default_currency' => 'gbp']);
        $this->assertSame('gbp', Currencies::default());

        Livewire::test(AccountSettingsPage::class)->fillForm(['default_currency' => 'cad'])->call('save');
        $this->assertSame('cad', $account->refresh()->settings['default_currency']);

        foreach (['XX', 'AA', 'ZZ'] as $code) {
            Livewire::test(AccountSettingsPage::class)->fillForm(['country' => $code])->call('save')->assertHasFormErrors(['country']);
        }
        $this->assertSame('IR', $account->refresh()->country);
    }
}
