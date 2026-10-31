<?php

namespace Tests\Feature\Security;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\ConfirmPassword;
use App\Filament\Pages\SecurityPage;
use App\Filament\Resources\ApiKeys\ApiKeyManager;
use App\Filament\Resources\ApiKeys\Pages\ManageApiKeys;
use App\Models\ApiKey;
use App\Models\User;
use App\Security\PasswordConfirmation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class SensitiveActionsTest extends TestCase
{
    private User $developer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->developer = User::create([
            'name' => 'Dev', 'email' => 'dev@example.com', 'password' => 'dev-password-123',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Developer,
        ]);
        $this->actingAs($this->developer);
        $this->travel(16)->minutes();
    }

    public function test_creating_an_api_key_needs_a_recent_password_confirmation(): void
    {
        Livewire::test(ManageApiKeys::class)
            ->mountAction('createKey')
            ->fillForm(['name' => 'CI', 'type' => 'secret', 'confirm_password' => 'wrong-password'])
            ->callMountedAction()
            ->assertHasFormErrors(['confirm_password']);
        $this->assertSame(0, ApiKey::query()->where('name', 'CI')->count());

        Livewire::test(ManageApiKeys::class)
            ->mountAction('createKey')
            ->fillForm(['name' => 'CI', 'type' => 'secret', 'confirm_password' => 'dev-password-123'])
            ->callMountedAction()
            ->assertActionMounted('reveal');

        // Confirmed now: no password field for the next 15 minutes.
        Livewire::test(ManageApiKeys::class)
            ->mountAction('createKey')
            ->fillForm(['name' => 'Second', 'type' => 'secret'])
            ->callMountedAction()
            ->assertActionMounted('reveal');
        $this->assertSame(2, ApiKey::query()->count());
    }

    public function test_the_service_refuses_without_confirmation_even_when_the_ui_is_skipped(): void
    {
        $this->expectException(AuthorizationException::class);

        app(ApiKeyManager::class)->create('sneaky', ApiKey::SECRET, null, null);
    }

    public function test_switching_to_live_mode_needs_the_password_once_per_session(): void
    {
        session()->forget('security.live_confirmed');

        $this->post('/dashboard/context/mode', ['mode' => 'live'])->assertRedirect('/dashboard/confirm-password');
        $this->assertFalse($this->developer->fresh()->dashboard_livemode);

        Livewire::test(ConfirmPassword::class)->fillForm(['password' => 'nope-nope-nope'])->call('confirm')->assertHasErrors(['data.password']);
        Livewire::test(ConfirmPassword::class)->fillForm(['password' => 'dev-password-123'])->call('confirm')->assertRedirect('/dashboard');
        $this->assertTrue($this->developer->fresh()->dashboard_livemode);

        $this->post('/dashboard/context/mode', ['mode' => 'test'])->assertRedirect('/dashboard');
        $this->travel(20)->minutes();
        $this->assertFalse(app(PasswordConfirmation::class)->isRecent());
        $this->post('/dashboard/context/mode', ['mode' => 'live'])->assertRedirect('/dashboard');
        $this->assertTrue($this->developer->fresh()->dashboard_livemode);
    }

    public function test_a_stored_live_mode_is_not_used_by_a_new_session(): void
    {
        $this->developer->forceFill(['dashboard_livemode' => true])->saveQuietly();
        session()->forget('security.live_confirmed');

        $this->get('/dashboard')->assertOk()->assertSeeHtml('value="test" class="px-3 py-1 bg-amber-500');
    }

    public function test_logging_out_other_sessions_keeps_this_one(): void
    {
        Notification::fake();
        app(PasswordConfirmation::class)->markConfirmed();

        Livewire::test(SecurityPage::class)->callAction('logoutOtherSessions')->assertNotified('Other sessions signed out');

        $this->assertNotNull($this->developer->fresh()->sessions_invalidated_at);
        $this->get('/dashboard/security')->assertOk()->assertSee('Recent activity')->assertSee('Other sessions signed out');
    }
}
