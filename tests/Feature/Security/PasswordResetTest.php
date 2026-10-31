<?php

namespace Tests\Feature\Security;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\Security\ResetPasswordNotification;
use App\Notifications\Security\SecurityAlert;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    protected bool $strictDashboardSecurity = true;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['security.password_reset.timebox_ms' => 1, 'app.url' => 'https://billing.example.test']);
        Notification::fake();
        $this->user = User::create([
            'name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'old-password-123',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Developer,
        ]);
    }

    private function requestReset(string $email): void
    {
        Livewire::test(RequestPasswordReset::class)
            ->fillForm(['email' => $email])
            ->call('request')
            ->assertNotified('Check your email');
    }

    private function resetUrl(): string
    {
        $url = null;
        Notification::assertSentTo($this->user, ResetPasswordNotification::class, function ($n) use (&$url) {
            $url = $n->url;

            return true;
        });

        return $url;
    }

    /** @return array{0: string, 1: string} email and token from the link */
    private function linkParts(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return [$query['email'], $query['token']];
    }

    private function reset(string $url, string $password): mixed
    {
        [$email, $token] = $this->linkParts($url);

        return Livewire::test(ResetPassword::class, ['email' => $email, 'token' => $token])
            ->fillForm(['password' => $password, 'passwordConfirmation' => $password])
            ->call('resetPassword');
    }

    public function test_known_and_unknown_emails_get_the_same_answer_and_only_known_ones_get_mail(): void
    {
        $this->requestReset('nobody@example.com');
        Notification::assertNothingSent();

        $this->requestReset('ADA@example.com');
        Notification::assertSentToTimes($this->user, ResetPasswordNotification::class, 1);
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        $this->assertFalse(Hash::needsRehash(DB::table('password_reset_tokens')->value('token')), 'token is stored hashed');
    }

    public function test_requests_per_email_are_throttled_silently(): void
    {
        foreach (range(1, 4) as $i) {
            $this->requestReset('ada@example.com');
        }

        Notification::assertSentToTimes($this->user, ResetPasswordNotification::class, 3);
    }

    public function test_the_link_is_built_on_app_url_not_on_the_host_header(): void
    {
        app('url')->setRequest(Request::create('http://evil.test/dashboard/password-reset/request'));

        $this->requestReset('ada@example.com');

        $this->assertStringStartsWith('https://billing.example.test/dashboard/password-reset/reset?', $this->resetUrl());
    }

    public function test_token_is_single_use_and_replaced_by_a_newer_request(): void
    {
        $this->requestReset('ada@example.com');
        $first = $this->resetUrl();
        Notification::fake();
        $this->requestReset('ada@example.com');
        $second = $this->resetUrl();

        $this->reset($first, 'brand-new-passphrase')->assertNotified(__('passwords.token'));
        $this->reset($second, 'brand-new-passphrase')->assertNotified(__('passwords.reset'));
        $this->travel(2)->minutes();
        $this->reset($second, 'another-passphrase-9')->assertNotified(__('passwords.token'));

        $this->assertTrue(Hash::check('brand-new-passphrase', $this->user->fresh()->password));
    }

    public function test_token_expires_after_thirty_minutes(): void
    {
        $this->requestReset('ada@example.com');
        $url = $this->resetUrl();

        $this->travel(31)->minutes();

        $this->reset($url, 'brand-new-passphrase')->assertNotified(__('passwords.token'));
        $this->assertTrue(Hash::check('old-password-123', $this->user->fresh()->password));
    }

    public function test_reset_signs_out_every_session_rotates_tokens_and_tells_the_user(): void
    {
        DB::table('sessions')->insert([
            ['id' => 'phone', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => now()->getTimestamp()],
            ['id' => 'other-user', 'user_id' => 999, 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ]);
        $remember = $this->user->remember_token;
        $this->requestReset('ada@example.com');
        config(['session.driver' => 'database']);

        $this->reset($this->resetUrl(), 'brand-new-passphrase')->assertNotified(__('passwords.reset'));

        $user = $this->user->fresh();
        $this->assertSame(['other-user'], DB::table('sessions')->pluck('id')->all());
        $this->assertNotNull($user->sessions_invalidated_at);
        $this->assertNotSame($remember, $user->remember_token);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Notification::assertSentTo($this->user, SecurityAlert::class, fn ($n) => $n->type === SecurityAlert::PASSWORD_CHANGED);
        $this->assertContains('auth.password_reset_completed', AuditLog::query()->pluck('action')->all());
        $this->assertGuest();
    }

    public function test_reset_does_not_bypass_the_second_factor(): void
    {
        $this->user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->requestReset('ada@example.com');
        $this->reset($this->resetUrl(), 'brand-new-passphrase');

        $login = Livewire::test(Login::class)
            ->fillForm(['email' => 'ada@example.com', 'password' => 'brand-new-passphrase'])
            ->call('authenticate');

        $this->assertNotNull($login->get('userUndertakingMultiFactorAuthentication'));
        $this->assertGuest();
    }

    public function test_reset_password_must_follow_the_policy(): void
    {
        $this->requestReset('ada@example.com');

        $this->reset($this->resetUrl(), 'short-pass')->assertHasFormErrors(['password']);
        $this->assertTrue(Hash::check('old-password-123', $this->user->fresh()->password));
    }
}
