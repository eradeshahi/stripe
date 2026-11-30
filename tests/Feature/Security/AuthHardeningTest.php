<?php

namespace Tests\Feature\Security;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Pages\TeamSettingsPage;
use App\Models\User;
use App\Notifications\Security\ResetPasswordNotification;
use App\Security\AccountLock;
use App\Security\TeamInvitations;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmailChange;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    protected bool $strictDashboardSecurity = true;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['security.password_reset.timebox_ms' => 1, 'app.url' => 'https://billing.example.test']);
        $this->user = User::create([
            'name' => 'Dev', 'email' => 'dev@example.com', 'password' => 'correct-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Developer,
        ]);
    }

    public function test_the_dashboard_cannot_be_framed_and_token_pages_send_no_referrer(): void
    {
        $this->get('/dashboard/login')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('Referrer-Policy', 'same-origin');

        $this->get('/dashboard/invitations/'.str_repeat('a', 64))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_emails_carrying_a_token_are_encrypted_on_the_queue(): void
    {
        config(['queue.default' => 'database']);

        Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'dev@example.com'])->call('request');
        app(TeamInvitations::class)->invite($this->billingAccount(), 'new@example.com', UserRole::Viewer, null);
        config(['security.login.account_lock_threshold' => 1]);
        app(AccountLock::class)->registerFailure($this->user);

        $payloads = DB::table('jobs')->pluck('payload')->implode("\n");
        $this->assertStringContainsString('ResetPasswordNotification', $payloads);
        $this->assertStringContainsString('TeamInvitationNotification', $payloads);
        $this->assertStringContainsString('AccountLocked', $payloads);
        $this->assertStringNotContainsString('billing.example.test', $payloads);
    }

    public function test_unlocking_a_member_needs_a_recent_password_confirmation(): void
    {
        $this->user->forceFill(['locked_at' => now(), 'failed_login_attempts' => 10])->saveQuietly();
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'owner-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        $this->actingAs($owner);

        Livewire::test(TeamSettingsPage::class)->callTableAction('unlock', $this->user)->assertHasTableActionErrors(['confirm_password']);
        $this->assertTrue($this->user->fresh()->isLocked());

        Livewire::test(TeamSettingsPage::class)->callTableAction('unlock', $this->user, ['confirm_password' => 'owner-password-1'])
            ->assertNotified('Member unlocked');
        $this->assertFalse($this->user->fresh()->isLocked());
    }

    public function test_email_change_links_are_built_on_app_url_not_on_the_host_header(): void
    {
        Notification::fake();
        $this->actingAs($this->user);
        app('url')->setRequest(Request::create('http://evil.test/dashboard/profile'));

        Livewire::test(EditProfile::class)
            ->fillForm(['email' => 'dev2@example.com', 'currentPassword' => 'correct-password-1'])
            ->call('save')
            ->assertHasNoFormErrors();

        // Filament 5.12+ mails the notice on demand to the current address instead of notifying the user model.
        Notification::assertSentOnDemand(NoticeOfEmailChangeRequest::class,
            fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === $this->user->email
                && str_starts_with($n->blockVerificationUrl, 'https://billing.example.test/'));
        Notification::assertSentOnDemand(VerifyEmailChange::class, fn ($n) => str_starts_with($n->url, 'https://billing.example.test/'));
    }

    /** MySQL collations match case, accent and width variants of an address; SQLite does not, so it skips there. */
    public function test_spelling_variants_of_an_address_share_its_throttles(): void
    {
        $variant = 'ｄév@example.com';

        if (! User::query()->where('email', $variant)->exists()) {
            $this->markTestSkipped('The database does not fold email variants.');
        }

        Notification::fake();
        foreach (range(1, 5) as $i) {
            Livewire::test(Login::class)->fillForm(['email' => 'dev@example.com', 'password' => 'wrong-password'])->call('authenticate');
        }

        Livewire::test(Login::class)->fillForm(['email' => $variant, 'password' => 'correct-password-1'])->call('authenticate')
            ->assertNotified('Too many sign-in attempts');
        $this->assertGuest();

        foreach (['dev@example.com', $variant, $variant, 'dev@example.com'] as $email) {
            Livewire::test(RequestPasswordReset::class)->fillForm(['email' => $email])->call('request');
        }
        Notification::assertSentToTimes($this->user, ResetPasswordNotification::class, 3);
    }
}
