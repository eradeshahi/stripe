<?php

namespace Tests\Feature\Security;

use App\Billing\Enums\UserRole;
use App\Billing\Support\BillingContext;
use App\Filament\Auth\Login;
use App\Filament\Pages\TeamSettingsPage;
use App\Filament\Support\TeamManager;
use App\Models\AuditLog;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Notifications\Security\AccountLocked;
use App\Notifications\Security\SecurityAlert;
use App\Security\LoginThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class LoginSecurityTest extends TestCase
{
    protected bool $strictDashboardSecurity = true;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->user = User::create([
            'name' => 'Dev', 'email' => 'dev@example.com', 'password' => 'correct-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Developer,
        ]);
    }

    private function attempt(string $password, string $email = 'dev@example.com'): mixed
    {
        return Livewire::test(Login::class)
            ->fillForm(['email' => $email, 'password' => $password])
            ->call('authenticate');
    }

    public function test_failures_lock_the_email_and_ip_pair_with_a_generic_message(): void
    {
        foreach (range(1, 5) as $i) {
            $this->attempt('wrong-password')->assertHasFormErrors(['email' => __('filament-panels::auth/pages/login.messages.failed')]);
            $this->travel(13)->seconds();
        }

        $this->attempt('correct-password-1')->assertNotified('Too many sign-in attempts');
        $this->assertGuest();
        $this->assertSame(1, SecurityEvent::query()->where('type', 'lockout')->count());

        // Unknown emails get exactly the same treatment, so lockouts reveal nothing.
        foreach (range(1, 5) as $i) {
            $this->attempt('whatever', 'ghost@example.com')->assertHasFormErrors(['email' => __('filament-panels::auth/pages/login.messages.failed')]);
            $this->travel(13)->seconds();
        }
        $this->attempt('whatever', 'ghost@example.com')->assertNotified('Too many sign-in attempts');

        $this->travel(61)->seconds();
        $this->attempt('correct-password-1')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_email_case_does_not_matter_for_sign_in_or_lockout(): void
    {
        $mixed = User::create([
            'name' => 'Mixed', 'email' => ' Mixed.Case@Example.com ', 'password' => 'correct-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Developer,
        ]);
        $this->assertSame('mixed.case@example.com', $mixed->fresh()->email);

        foreach (range(1, 5) as $i) {
            $this->attempt('wrong-password', $i % 2 ? 'MIXED.case@example.com' : 'mixed.case@example.com');
            $this->travel(13)->seconds();
        }
        $this->attempt('correct-password-1', 'Mixed.Case@EXAMPLE.com')->assertNotified('Too many sign-in attempts');

        $this->travel(61)->seconds();
        $this->attempt('correct-password-1', 'Mixed.Case@EXAMPLE.com')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($mixed);
    }

    public function test_repeated_lockouts_double_up_to_the_cap(): void
    {
        $throttle = app(LoginThrottle::class);
        $lockouts = [];

        foreach (range(1, 8) as $round) {
            foreach (range(1, 5) as $i) {
                $lockout = $throttle->hit('dev@example.com', '10.0.0.1');
            }
            $lockouts[] = $lockout;
        }

        $this->assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600], $lockouts);
        $this->assertGreaterThan(0, $throttle->availableIn('DEV@example.com', '10.0.0.1'));
        $this->assertSame(0, $throttle->availableIn('dev@example.com', '10.0.0.2'));
    }

    public function test_too_many_failures_lock_the_account_until_the_emailed_link_is_used_once(): void
    {
        config(['security.login.account_lock_threshold' => 3]);

        foreach (range(1, 3) as $i) {
            $this->attempt('wrong-password');
            $this->travel(20)->seconds();
        }

        $this->assertTrue($this->user->fresh()->isLocked());
        $url = null;
        Notification::assertSentTo($this->user, AccountLocked::class, function ($n) use (&$url) {
            $url = $n->unlockUrl;

            return true;
        });

        // The right password on a locked account fails exactly like a wrong one.
        $this->attempt('correct-password-1')->assertHasFormErrors(['email' => __('filament-panels::auth/pages/login.messages.failed')]);
        $this->assertGuest();

        $this->get($url)->assertRedirect('/dashboard/login');
        $this->assertFalse($this->user->fresh()->isLocked());

        $this->user->forceFill(['locked_at' => now()->addSecond()])->saveQuietly();
        $this->get($url)->assertRedirect('/dashboard/login');
        $this->assertTrue($this->user->fresh()->isLocked(), 'the link only lifts the lock it was sent for');

        $this->get(str_replace('lock=', 'lock=1', $url))->assertForbidden();
    }

    public function test_the_owner_of_another_account_the_user_joined_cannot_lift_the_lock(): void
    {
        $elsewhere = $this->createAccount('Elsewhere');
        $this->user->memberships()->attach($elsewhere->id, ['role' => UserRole::Viewer->value]);
        $this->user->forceFill(['locked_at' => now(), 'failed_login_attempts' => 10])->saveQuietly();
        $owner = User::create([
            'name' => 'Other owner', 'email' => 'other-owner@example.com', 'password' => 'owner-password-1',
            'account_id' => $elsewhere->id, 'role' => UserRole::Owner,
        ]);
        $this->strictDashboardSecurity = false;
        $this->actingAs($owner);

        try {
            app(BillingContext::class)->runAs($elsewhere, false, fn () => app(TeamManager::class)->unlock($this->user));
            $this->fail('The lock was lifted.');
        } catch (ValidationException) {
            $this->assertTrue($this->user->fresh()->isLocked());
        }
    }

    public function test_an_owner_can_unlock_a_member(): void
    {
        $this->user->forceFill(['locked_at' => now(), 'failed_login_attempts' => 10])->saveQuietly();
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'owner-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        $this->strictDashboardSecurity = false;
        $this->actingAs($owner);

        Livewire::test(TeamSettingsPage::class)->callTableAction('unlock', $this->user)->assertNotified('Member unlocked');

        $this->assertFalse($this->user->fresh()->isLocked());
        $this->assertSame(0, $this->user->fresh()->failed_login_attempts);
    }

    public function test_sign_ins_are_audited_without_passwords_and_a_new_device_is_emailed(): void
    {
        $this->attempt('wrong-password-xyz');
        $this->attempt('correct-password-1')->assertHasNoFormErrors();
        Notification::assertNotSentTo($this->user, SecurityAlert::class);

        auth()->logout();
        $this->travel(1)->minutes();
        $this->attempt('correct-password-1')->assertHasNoFormErrors();
        Notification::assertNotSentTo($this->user, SecurityAlert::class);

        // Another network is a new device; another address in that same /24 is not.
        $this->signInFrom('203.0.113.7', 'Symfony');
        $this->signInFrom('203.0.113.99', 'Symfony');
        Notification::assertSentToTimes($this->user, SecurityAlert::class, 1);
        Notification::assertSentTo($this->user, SecurityAlert::class, fn ($n) => $n->type === SecurityAlert::NEW_DEVICE && $n->ip === '203.0.113.7');

        $actions = AuditLog::query()->pluck('action');
        $this->assertContains('auth.login_failed', $actions);
        $this->assertContains('auth.login_succeeded', $actions);
        $this->assertContains('auth.new_device', $actions);
        $this->assertStringNotContainsString('wrong-password-xyz', json_encode([AuditLog::all(), SecurityEvent::all()]));
        $this->assertSame(2, $this->user->devices()->count());
    }

    private function signInFrom(string $ip, string $agent): void
    {
        auth()->logout();
        $this->app->instance('request', Request::create('/dashboard/login', 'POST', server: ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $agent]));
        auth()->login($this->user);
    }

    public function test_remember_me_is_not_offered(): void
    {
        $this->get('/dashboard/login')->assertOk()->assertDontSee('Remember me');
    }

    public function test_idle_sessions_and_old_sessions_end_server_side(): void
    {
        $this->strictDashboardSecurity = false;
        $this->actingAs($this->user)->get('/dashboard')->assertOk();

        $this->travel(29)->minutes();
        $this->get('/dashboard')->assertOk();

        $this->travel(31)->minutes();
        $this->get('/dashboard')->assertRedirect('/dashboard/login');
        $this->assertGuest();

        $this->actingAs($this->user)->get('/dashboard')->assertOk();
        foreach (range(1, 25) as $i) {
            $this->travel(29)->minutes();
            $this->get('/dashboard');
        }
        $this->get('/dashboard')->assertRedirect('/dashboard/login');
    }

    public function test_a_password_change_ends_the_users_other_sessions(): void
    {
        $this->attempt('correct-password-1')->assertHasNoFormErrors();
        $this->get('/dashboard')->assertOk();

        // Changed from another device: this test's session is now "the other one".
        $this->travel(5)->seconds();
        $this->app['auth']->forgetGuards();
        $this->user->fresh()->update(['password' => 'changed-elsewhere-1']);

        $this->get('/dashboard')->assertRedirect('/dashboard/login');
        $this->assertGuest();
    }
}
