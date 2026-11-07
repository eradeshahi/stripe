<?php

namespace Tests\Feature\Platform;

use App\Billing\Enums\UserRole;
use App\Billing\Services\PlatformAccounts;
use App\Filament\Pages\AccountSettingsPage;
use App\Models\Account;
use App\Models\Event;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class AccountResourceTest extends TestCase
{
    /** @return list<Event> account.updated events of the account, oldest first */
    private function events(Account $account, ?bool $livemode = null): array
    {
        return Event::query()->withoutGlobalScopes()->where('account_id', $account->id)->where('type', 'account.updated')
            ->when($livemode !== null, fn ($q) => $q->where('livemode', $livemode))->orderBy('created_at')->orderBy('id')->get()->all();
    }

    private function platformAdmin(): User
    {
        $admin = User::create(['name' => 'Ops', 'email' => 'ops@platform.test', 'password' => 'secret-pass']);
        $admin->forceFill(['is_platform_admin' => true, 'email_verified_at' => now()])->save();

        return $admin;
    }

    public function test_retrieve_shows_the_safe_settings_in_either_mode_and_no_secrets(): void
    {
        $account = $this->billingAccount();
        $account->forceFill(['country' => 'IR', 'locale' => 'fa', 'settings' => ['default_currency' => 'IRR', 'require_mfa' => true]])->save();

        $body = $this->getJson('/v1/account', $this->apiHeaders())->assertOk()
            ->assertJsonPath('object', 'account')->assertJsonPath('id', $account->id)->assertJsonPath('name', 'Acme')
            ->assertJsonPath('country', 'IR')->assertJsonPath('default_currency', 'irr')
            ->assertJsonPath('settings.locale', 'fa')->assertJsonPath('settings.timezone', 'UTC')
            ->assertJsonPath('live_mode.enabled', true)->assertJsonPath('suspended', false)->json();

        $this->assertSame($body, $this->getJson('/v1/account', $this->apiHeaders(true))->assertOk()->json());
        $this->assertStringNotContainsString('require_mfa', json_encode($body));
        $this->assertStringNotContainsString('sk_', json_encode($body));

        $this->getJson('/v1/account', $this->restrictedHeaders(['account' => 'read']))->assertOk();
        $this->getJson('/v1/account', $this->restrictedHeaders(['customers' => 'read']))->assertStatus(403);
        $this->postJson('/v1/account', [], $this->apiHeaders())->assertStatus(405);
    }

    public function test_approval_and_suspension_emit_account_updated_without_secrets(): void
    {
        $account = $this->billingAccount();
        $account->forceFill(['live_enabled' => false])->save();
        $admin = $this->platformAdmin();
        $this->actingAs($admin);
        $platform = app(PlatformAccounts::class);

        $this->assertTrue($platform->approveLive($admin, $account));
        $this->assertCount(1, $this->events($account, false));
        $this->assertCount(1, $this->events($account, true));
        $event = $this->events($account, false)[0];
        $this->assertSame('account', $event->data['object']);
        $this->assertTrue($event->data['live_mode']['enabled']);
        $this->assertFalse($event->previous_attributes['live_mode']['enabled']);

        $this->assertFalse($platform->approveLive($admin, $account));
        $this->assertCount(2, Event::query()->withoutGlobalScopes()->where('type', 'account.updated')->get());

        $this->assertTrue($platform->suspend($admin, $account, 'Chargeback abuse'));
        $last = array_last($this->events($account, true));
        $this->assertTrue($last->data['suspended']);
        $this->assertFalse($last->previous_attributes['suspended']);
        $this->assertStringNotContainsString('Chargeback abuse', json_encode($last->data));

        $this->getJson('/v1/account', $this->apiHeaders())->assertStatus(403)->assertJsonPath('error.code', 'account_suspended');
        $platform->unsuspend($admin, $account);
        $this->getJson('/v1/events?type=account.updated', $this->apiHeaders())->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_a_revoked_account_still_tells_its_live_endpoints_and_unapproved_accounts_get_test_events_only(): void
    {
        $account = $this->billingAccount();
        $admin = $this->platformAdmin();
        $this->actingAs($admin);
        $platform = app(PlatformAccounts::class);

        $platform->revokeLive($admin, $account);
        $this->assertCount(1, $this->events($account, true));

        $platform->suspend($admin, $account);
        $account->forceFill(['live_enabled' => false])->save();
        $platform->unsuspend($admin, $account);
        $this->assertCount(1, $this->events($account, true));
        $this->assertCount(3, $this->events($account, false));
    }

    public function test_dashboard_changes_to_exposed_settings_emit_the_event_and_unexposed_ones_do_not(): void
    {
        $account = $this->billingAccount();
        $this->actingAs(User::create([
            'name' => 'Owner', 'email' => 'owner@acme.test', 'password' => 'secret-pass', 'account_id' => $account->id, 'role' => UserRole::Owner,
        ]));

        Livewire::test(AccountSettingsPage::class)
            ->fillForm(['country' => 'ir', 'default_currency' => 'eur', 'locale' => 'fa'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['IR', 'eur'], [$account->fresh()->country, $this->getJson('/v1/account', $this->apiHeaders())->json('default_currency')]);
        $this->assertCount(1, $this->events($account, false));
        $this->assertSame(['en', 'UTC'], [$this->events($account, false)[0]->previous_attributes['settings']['locale'], $this->events($account, false)[0]->previous_attributes['settings']['timezone']]);

        Livewire::test(AccountSettingsPage::class)->fillForm(['require_mfa' => true])->call('save')->assertHasNoFormErrors();
        $this->assertCount(1, $this->events($account, false));

        Livewire::test(AccountSettingsPage::class)->fillForm(['country' => 'USA'])->call('save')->assertHasFormErrors(['country']);
    }
}
