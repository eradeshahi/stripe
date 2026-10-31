<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Services\AuditLogger;
use App\Billing\Support\AccountProvisioner;
use App\Filament\Resources\ApiKeys\Pages\ManageApiKeys;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardFoundationTest extends TestCase
{
    private function userWithRole(UserRole $role, ?Account $account = null): User
    {
        return User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => ($account ?? $this->billingAccount())->id, 'role' => $role,
        ]);
    }

    public function test_account_created_by_the_command_can_log_in(): void
    {
        $created = app(AccountProvisioner::class)->create('Globex', 'owner@globex.test');

        $this->get('/dashboard')->assertRedirect('/dashboard/login');

        Livewire::test(Login::class)
            ->fillForm(['email' => 'owner@globex.test', 'password' => $created['password']])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        // The printed initial password must be replaced before anything else (then MFA enrollment, as an owner).
        $this->assertAuthenticatedAs($created['user']);
        $this->get('/dashboard')->assertRedirect('/dashboard/profile');
        $this->get('/dashboard/profile')->assertOk()->assertSee('choose a new password');
    }

    public function test_mode_toggle_persists_and_isolates_data(): void
    {
        $admin = $this->userWithRole(UserRole::Admin);
        $account = $this->billingAccount();
        $this->inMode(false, fn () => ApiKey::issue($account, false, name: 'Visible in test'));
        $this->inMode(true, fn () => ApiKey::issue($account, true, name: 'Visible in live'));
        $other = $this->createAccount('Rival');
        ApiKey::issue($other, false, name: 'Rival key');

        $this->actingAs($admin)->get('/dashboard/api-keys')
            ->assertOk()->assertSee('Visible in test')->assertDontSee('Visible in live')->assertDontSee('Rival key');

        $this->post('/dashboard/context/mode', ['mode' => 'live'])->assertRedirect();
        $this->assertTrue($admin->fresh()->dashboard_livemode);

        $this->get('/dashboard/api-keys')
            ->assertOk()->assertSee('Visible in live')->assertDontSee('Visible in test')->assertDontSee('Rival key');

        $this->post('/dashboard/context/mode', ['mode' => 'bogus'])->assertSessionHasErrors('mode');
    }

    public function test_account_switcher_only_offers_own_accounts(): void
    {
        $user = $this->userWithRole(UserRole::Viewer);
        $second = $this->createAccount('Second Co');
        $stranger = $this->createAccount('Stranger');
        $user->memberships()->attach($second->id, ['role' => 'developer']);

        $this->actingAs($user)->post('/dashboard/context/account', ['account' => $stranger->id])->assertForbidden();
        $this->post('/dashboard/context/account', ['account' => $second->id])->assertRedirect();

        $this->assertSame($second->id, $user->fresh()->current_account_id);
        $this->assertSame(UserRole::Developer, $user->roleIn($second->id));
        $this->get('/dashboard/api-keys')->assertOk();
    }

    public function test_roles_gate_api_keys_and_writes(): void
    {
        $developer = $this->userWithRole(UserRole::Developer);

        $this->actingAs($this->userWithRole(UserRole::Viewer))->get('/dashboard/api-keys')->assertForbidden();
        $this->flushSession();
        $this->actingAs($developer)->get('/dashboard/api-keys')->assertOk();

        $this->assertFalse($developer->role->canManageBilling());
        $this->assertTrue(UserRole::Admin->canManageBilling());
        $this->assertFalse(UserRole::Admin->canManageAccount());
    }

    public function test_api_key_create_roll_and_revoke_are_audited(): void
    {
        $developer = $this->userWithRole(UserRole::Developer);
        $this->actingAs($developer);

        $page = Livewire::test(ManageApiKeys::class)
            ->mountAction('createKey')
            ->fillForm(['name' => 'CI key', 'type' => 'secret'])
            ->callMountedAction()
            ->assertActionMounted('reveal');

        $key = ApiKey::query()->where('name', 'CI key')->firstOrFail();

        $page->unmountAction()->callTableAction('roll', $key, ['expire_in_hours' => 0]);
        $this->assertNotNull($key->fresh()->revoked_at);
        $this->assertSame(2, ApiKey::query()->where('name', 'CI key')->count());

        $fresh = ApiKey::query()->where('name', 'CI key')->whereNull('revoked_at')->firstOrFail();
        $page->unmountAction()->callTableAction('revoke', $fresh);
        $this->assertNotNull($fresh->fresh()->revoked_at);

        $logs = AuditLog::query()->orderBy('created_at')->pluck('action')->all();
        $this->assertSame(['api_key.created', 'api_key.rolled', 'api_key.revoked'], $logs);
        $this->assertSame($developer->id, AuditLog::query()->first()->user_id);
        $this->assertDoesNotMatchRegularExpression('/sk_test_[A-Za-z0-9]{30,}/', json_encode(AuditLog::all()->toArray()));
    }

    public function test_dashboard_model_mutations_are_audited_with_before_and_after(): void
    {
        $customer = $this->makeCustomer();
        app(AuditLogger::class)->begin($this->userWithRole(UserRole::Admin), '203.0.113.9');

        $customer->update(['name' => 'Renamed', 'email' => 'new@example.com']);
        $customer->delete();

        $updated = AuditLog::query()->where('action', 'customer.updated')->firstOrFail();
        $this->assertSame('Jenny Rosen', $updated->before['name']);
        $this->assertSame('Renamed', $updated->after['name']);
        $this->assertSame('203.0.113.9', $updated->ip);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.deleted', 'object_id' => $customer->id]);
        $this->assertSame(2, AuditLog::query()->count());
    }
}
