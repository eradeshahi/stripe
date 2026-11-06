<?php

namespace Tests\Feature\Onboarding;

use App\Billing\Enums\UserRole;
use App\Billing\Services\SignupService;
use App\Filament\Auth\Register;
use App\Http\Rules\SignupEmail;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\User;
use Filament\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class SignupTest extends TestCase
{
    /** @param  array<string, string>  $overrides */
    private function signUp(array $overrides = []): void
    {
        Livewire::test(Register::class)
            ->fillForm($overrides + [
                'name' => 'Ada Lovelace', 'account_name' => 'Analytical Engines', 'email' => 'ada@engines.test',
                'password' => 'correct horse battery', 'passwordConfirmation' => 'correct horse battery',
            ])
            ->call('register');
    }

    public function test_signup_is_not_found_while_the_flag_is_off(): void
    {
        config(['billing.signup.enabled' => false]);

        $this->get('/dashboard/register')->assertNotFound();

        Livewire::test(Register::class)->assertNotFound();
        $this->assertSame(0, User::query()->where('email', 'ada@engines.test')->count());
    }

    public function test_signup_creates_a_live_locked_tenant_and_an_unverified_user_cannot_enter_the_panel(): void
    {
        Notification::fake();

        $this->get('/dashboard/register')->assertOk()->assertSee('Company or product name');
        $this->signUp();

        $user = User::query()->where('email', 'ada@engines.test')->firstOrFail();
        $account = $user->account;
        $this->assertSame(UserRole::Owner, $user->role);
        $this->assertTrue($account->self_service);
        $this->assertFalse($account->live_enabled);
        $this->assertSame('Analytical Engines', $account->name);
        $this->assertSame(1, ApiKey::query()->where('account_id', $account->id)->where('livemode', false)->count());
        $this->assertSame(0, ApiKey::query()->where('account_id', $account->id)->where('livemode', true)->count());
        Notification::assertSentTo($user, VerifyEmail::class);

        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertRedirect('/dashboard/email-verification/prompt');
        $this->get('/dashboard/api-keys')->assertRedirect('/dashboard/email-verification/prompt');

        $user->markEmailAsVerified();
        $this->strictDashboardSecurity = true;
        $this->actingAs($user->fresh())->get('/dashboard')->assertRedirect('/dashboard/multi-factor-authentication/set-up');

        $this->strictDashboardSecurity = false;
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
    }

    public function test_the_test_key_is_revealed_once_and_works(): void
    {
        $user = app(SignupService::class)->register('Ada', 'ada@engines.test', 'Engines', 'correct horse battery');
        $user->markEmailAsVerified();

        $this->actingAs($user)->get('/dashboard/api-keys')->assertOk()->assertSee('Copy your API key')->assertSee('sk_test_');
        $this->get('/dashboard/api-keys')->assertOk()->assertDontSee('Copy your API key');

        $key = app(SignupService::class)->register('Grace', 'grace@engines.test', 'Compilers', 'correct horse battery');
        $plain = app(SignupService::class)->pullRevealKey($key);
        $this->assertStringStartsWith('sk_test_', $plain);
        $this->assertNull(app(SignupService::class)->pullRevealKey($key));
        $this->getJson('/v1/customers', ['Authorization' => 'Bearer '.$plain])->assertOk();
    }

    public function test_weak_passwords_disposable_and_duplicate_emails_are_rejected(): void
    {
        // Filament allows two register calls a minute; reset between attempts.
        $lead = function (array $data) {
            Cache::flush();

            return Livewire::test(Register::class)->fillForm($data + [
                'name' => 'Ada', 'account_name' => 'Engines', 'email' => 'ada@engines.test',
                'password' => 'correct horse battery', 'passwordConfirmation' => 'correct horse battery',
            ])->call('register');
        };

        $lead(['password' => 'short-pass1', 'passwordConfirmation' => 'short-pass1'])->assertHasFormErrors(['password']);
        $lead(['email' => 'throwaway@mailinator.com'])->assertHasFormErrors(['email']);

        User::create(['name' => 'Taken', 'email' => 'taken@engines.test', 'password' => 'secret-pass']);
        $lead(['email' => 'taken@engines.test'])->assertHasFormErrors(['email']);
        $lead(['email' => 'Taken@Engines.test'])->assertHasFormErrors(['email']);
        $lead(['email' => 'x@inbox.mailinator.com'])->assertHasFormErrors(['email']);

        // An operator-created user stored with mixed case still blocks the same address.
        User::create(['name' => 'Mixed', 'email' => 'Mixed@Engines.test', 'password' => 'secret-pass']);
        $lead(['email' => 'mixed@engines.test'])->assertHasFormErrors(['email']);

        $this->assertSame(2, User::query()->count());
    }

    public function test_the_mx_check_is_optional(): void
    {
        $rule = new class extends SignupEmail
        {
            protected function acceptsMail(string $domain): bool
            {
                return false;
            }
        };
        $failures = [];
        $fail = function (string $message) use (&$failures): void {
            $failures[] = $message;
        };

        config(['billing.signup.check_email_mx' => false]);
        $rule->validate('email', 'ada@nomail.test', $fail);
        $this->assertSame([], $failures);

        config(['billing.signup.check_email_mx' => true]);
        $rule->validate('email', 'ada@nomail.test', $fail);
        $this->assertCount(1, $failures);
    }

    public function test_signups_are_throttled_per_ip(): void
    {
        config(['billing.signup.max_per_hour' => 1]);

        $this->signUp(['email' => 'one@engines.test']);
        auth()->logout();
        $this->signUp(['email' => 'two@engines.test']);

        $this->assertSame(['one@engines.test'], User::query()->pluck('email')->all());
        $this->assertSame(1, Account::query()->where('self_service', true)->count());
    }
}
