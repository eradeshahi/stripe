<?php

namespace Tests\Feature\Security;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\Login;
use App\Filament\Pages\AccountSettingsPage;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\Security\SecurityAlert;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class MultiFactorTest extends TestCase
{
    protected bool $strictDashboardSecurity = true;

    private function member(UserRole $role, string $email): User
    {
        return User::create([
            'name' => 'Member', 'email' => $email, 'password' => 'member-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
    }

    public function test_owners_and_admins_cannot_use_the_panel_before_enrolling(): void
    {
        foreach ([UserRole::Owner, UserRole::Admin] as $role) {
            $this->flushSession();
            $this->actingAs($this->member($role, $role->value.'@example.com'));

            $this->get('/dashboard')->assertRedirect('/dashboard/multi-factor-authentication/set-up');
            $this->get('/dashboard/customers')->assertRedirect('/dashboard/multi-factor-authentication/set-up');
            $this->get('/dashboard/multi-factor-authentication/set-up')->assertOk();
            $this->get('/dashboard/profile')->assertOk();
        }

        $this->flushSession();
        $this->actingAs($viewer = $this->member(UserRole::Viewer, 'viewer@example.com'))->get('/dashboard')->assertOk();

        $viewer->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->get('/dashboard')->assertOk();
    }

    public function test_an_owner_can_require_mfa_for_every_member(): void
    {
        $developer = $this->member(UserRole::Developer, 'dev@example.com');
        $this->actingAs($developer)->get('/dashboard')->assertOk();

        $owner = $this->member(UserRole::Owner, 'owner@example.com');
        $owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->flushSession();
        $this->actingAs($owner);
        // Changing the requirement (either way) is a sensitive action.
        Livewire::test(AccountSettingsPage::class)->fillForm(['require_mfa' => true])->call('save')->assertHasFormErrors(['confirm_password' => 'required']);
        $this->assertFalse((bool) ($this->billingAccount()->fresh()->settings['require_mfa'] ?? false));
        Livewire::test(AccountSettingsPage::class)->fillForm(['require_mfa' => true, 'confirm_password' => 'member-password-1'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('account.mfa_requirement_changed', AuditLog::query()->latest('created_at')->first()->action);

        $this->flushSession();
        $this->actingAs($developer->fresh())->get('/dashboard')->assertRedirect('/dashboard/multi-factor-authentication/set-up');
    }

    public function test_recovery_codes_are_hashed_and_work_once(): void
    {
        Notification::fake();
        $mfa = app(AppAuthentication::class)->recoverable();
        $user = $this->member(UserRole::Developer, 'dev@example.com');
        $user->saveAppAuthenticationSecret($mfa->generateSecret());
        $codes = $mfa->generateRecoveryCodes();
        $mfa->saveRecoveryCodes($user, $codes);

        $this->assertTrue(Hash::check($codes[0], $user->fresh()->app_authentication_recovery_codes[0]));
        $this->assertStringNotContainsString($codes[0], (string) $user->fresh()->getRawOriginal('app_authentication_recovery_codes'));

        $signIn = fn () => Livewire::test(Login::class)
            ->fillForm(['email' => 'dev@example.com', 'password' => 'member-password-1'])
            ->call('authenticate')
            ->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', $codes[0])
            ->call('authenticate');

        $signIn()->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertCount(7, $user->fresh()->app_authentication_recovery_codes);
        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === SecurityAlert::RECOVERY_CODE_USED);

        auth()->logout();
        $signIn()->assertHasErrors();
        $this->assertGuest();
        $this->assertSame(1, $user->fresh()->failed_login_attempts);
    }

    public function test_enabling_and_disabling_mfa_is_emailed_and_audited(): void
    {
        Notification::fake();
        $user = $this->member(UserRole::Developer, 'dev@example.com');

        $user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $user->saveAppAuthenticationSecret(null);

        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === SecurityAlert::MFA_ENABLED);
        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === SecurityAlert::MFA_DISABLED);
        $this->assertEqualsCanonicalizing(
            ['auth.mfa_enabled', 'auth.mfa_disabled'],
            AuditLog::query()->where('livemode', false)->pluck('action')->all(),
        );
    }
}
