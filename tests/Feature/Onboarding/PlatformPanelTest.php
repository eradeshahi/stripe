<?php

namespace Tests\Feature\Onboarding;

use App\Billing\Enums\UserRole;
use App\Billing\Services\CouponService;
use App\Billing\Services\DiscountService;
use App\Billing\Services\MetricsService;
use App\Billing\Services\MetricsSnapshots;
use App\Billing\Services\PlatformAccounts;
use App\Billing\Services\SignupService;
use App\Filament\Platform\Pages\SystemHealth;
use App\Filament\Platform\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Platform\Resources\AuditLogs\Pages\ListPlatformAuditLogs;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AccountAccessChanged;
use App\Security\PasswordConfirmation;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlatformPanelTest extends TestCase
{
    private function platformAdmin(): User
    {
        $admin = User::create(['name' => 'Ops', 'email' => 'ops@platform.test', 'password' => 'secret-pass']);
        $admin->forceFill(['is_platform_admin' => true, 'email_verified_at' => now()])->save();

        return $admin;
    }

    private function signedUpAccount(): Account
    {
        return app(SignupService::class)->register('Ada', 'ada@engines.test', 'Engines', 'correct horse battery')->account;
    }

    public function test_the_command_grants_and_revokes_platform_admin(): void
    {
        $user = User::create(['name' => 'Ops', 'email' => 'ops@platform.test', 'password' => 'secret-pass']);
        $this->assertFalse($user->fresh()->is_platform_admin);

        $this->artisan('billing:platform-admin', ['email' => 'ops@platform.test'])->assertSuccessful();
        $this->assertTrue($user->fresh()->is_platform_admin);

        $this->artisan('billing:platform-admin', ['email' => 'ops@platform.test', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->is_platform_admin);

        $this->artisan('billing:platform-admin', ['email' => 'nobody@platform.test'])->assertFailed();
    }

    public function test_only_platform_admins_enter_the_platform_panel_and_they_see_no_tenant_dashboard(): void
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@acme.test', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);

        $this->get('/platform')->assertRedirect('/platform/login');
        $this->actingAs($owner)->get('/platform')->assertForbidden();
        $this->get('/platform/accounts')->assertForbidden();

        $admin = $this->platformAdmin();
        $this->actingAs($admin);
        foreach (['', '/accounts', '/audit-logs', '/system-health'] as $path) {
            $this->get('/platform'.$path)->assertOk();
        }
        $this->get('/dashboard')->assertForbidden();

        $this->assertFalse($admin->canAccessPanel(Filament::getPanel('dashboard')));
        $this->assertFalse($owner->canAccessPanel(Filament::getPanel('platform')));
    }

    public function test_accounts_list_shows_aggregates_only_and_admins_approve_revoke_and_suspend(): void
    {
        Notification::fake();
        $account = $this->signedUpAccount();
        $this->inMode(true, function () {
            $this->makeSubscription(null, $this->makePrice(['unit_amount' => 4200]));
            $this->makeCustomer(['name' => 'Secret Customer', 'email' => 'secret@customer.test']);
        }, $this->billingAccount());
        $admin = $this->platformAdmin();
        Filament::setCurrentPanel('platform');
        $this->actingAs($admin);

        $page = Livewire::test(ListAccounts::class)
            ->assertCanSeeTableRecords([$account, $this->billingAccount()])
            ->assertSee('Engines')->assertSee('ada@engines.test')
            ->assertSee('42.00 USD')
            ->assertSee('2 live / 0 test')->assertSee('1 live / 0 test')
            ->assertDontSee('Secret Customer')->assertDontSee('secret@customer.test');

        $page->callTableAction('approveLive', $account);
        $this->assertTrue($account->fresh()->live_enabled);
        $this->assertNotNull($account->fresh()->live_approved_at);

        $page->callTableAction('revokeLive', $account);
        $this->assertFalse($account->fresh()->live_enabled);

        $page->callTableAction('suspend', $account, ['reason' => 'Chargeback abuse']);
        $this->assertTrue($account->fresh()->isSuspended());
        $this->assertSame('Chargeback abuse', $account->fresh()->suspended_reason);

        $page->callTableAction('unsuspend', $account);
        $this->assertFalse($account->fresh()->isSuspended());

        $this->assertSame(
            ['platform.live_access_approved', 'platform.live_access_revoked', 'platform.account_suspended', 'platform.account_unsuspended'],
            AuditLog::query()->withoutGlobalScopes()->where('account_id', $account->id)->orderBy('created_at')->orderBy('id')->pluck('action')->all(),
        );
        Notification::assertSentTo($account->users()->first(), AccountAccessChanged::class, 4);
    }

    public function test_accounts_list_computes_live_mrr_for_the_page_in_a_constant_number_of_queries(): void
    {
        $this->inMode(true, fn () => $this->makeSubscription(null, $this->makePrice(['unit_amount' => 1000])), $this->billingAccount());
        // A customer-level coupon counts too, although the platform panel has no billing context for the coupon lookup.
        $this->inMode(true, function () {
            app(CouponService::class)->create(['id' => 'QUARTER', 'percent_off' => 25, 'duration' => 'forever']);
            $customer = $this->makeCustomer();
            app(DiscountService::class)->redeem(app(DiscountService::class)->resolve('QUARTER', null), $customer);
            $this->makeSubscription($customer, $this->makePrice(['unit_amount' => 8000]));
        }, $this->createAccount('Co discounted'));
        $this->actingAs($this->platformAdmin());
        Filament::setCurrentPanel('platform');

        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListAccounts::class);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $few = $count();

        foreach ([2000, 3000, 4000, 5000] as $amount) {
            $this->inMode(true, fn () => $this->makeSubscription(null, $this->makePrice(['unit_amount' => $amount])), $this->createAccount("Co {$amount}"));
        }

        $many = $count();

        $this->assertSame($few, $many);
        Livewire::test(ListAccounts::class)->assertSee('10.00 USD')->assertSee('20.00 USD')->assertSee('50.00 USD')->assertSee('60.00 USD')->assertDontSee('80.00 USD');
    }

    public function test_accounts_list_reads_mrr_from_snapshots_and_computes_live_only_for_accounts_without_one(): void
    {
        $snapshotted = $this->billingAccount();
        $this->inMode(true, fn () => $this->makeSubscription(null, $this->makePrice(['unit_amount' => 1000])), $snapshotted);
        app(MetricsSnapshots::class)->refreshAll();
        $fresh = $this->createAccount('Fresh Co');
        $this->inMode(true, fn () => $this->makeSubscription(null, $this->makePrice(['unit_amount' => 2000])), $fresh);
        $this->actingAs($this->platformAdmin());
        Filament::setCurrentPanel('platform');

        $this->partialMock(MetricsService::class, function ($mock) use ($fresh) {
            $mock->shouldReceive('liveMrrForAccounts')->once()->withArgs(fn (array $ids) => $ids === [(string) $fresh->getKey()])->andReturn([(string) $fresh->getKey() => ['usd' => 2000]]);
        });

        Livewire::test(ListAccounts::class)->assertSee('10.00 USD')->assertSee('20.00 USD');
    }

    public function test_replayed_platform_actions_are_no_ops_and_membership_owners_are_told(): void
    {
        Notification::fake();
        $account = $this->signedUpAccount();
        $coOwner = User::create(['name' => 'Co', 'email' => 'co@engines.test', 'password' => 'secret-pass']);
        $coOwner->memberships()->attach($account->id, ['role' => UserRole::Owner->value]);
        $admin = $this->platformAdmin();
        $platform = app(PlatformAccounts::class);

        try {
            $platform->approveLive($admin, $account);
            $this->fail('Platform actions need a recent password confirmation.');
        } catch (AuthorizationException) {
        }

        app(PasswordConfirmation::class)->markConfirmed();
        $this->assertTrue($platform->approveLive($admin, $account));
        $approvedAt = $account->fresh()->live_approved_at;
        $this->travel(5)->minutes();
        $this->assertFalse($platform->approveLive($admin, $account->fresh()));
        $this->assertEquals($approvedAt, $account->fresh()->live_approved_at);

        $this->assertTrue($platform->suspend($admin, $account, 'Fraud'));
        $this->assertFalse($platform->suspend($admin, $account, 'Again'));
        $this->assertSame('Fraud', $account->fresh()->suspended_reason);

        $logs = AuditLog::query()->withoutGlobalScopes()->where('account_id', $account->id)->orderBy('created_at')->get();
        $this->assertSame(['platform.live_access_approved', 'platform.account_suspended'], $logs->pluck('action')->all());
        $this->assertSame(['live_enabled' => false, 'live_approved_at' => null], $logs[0]->before);
        $this->assertSame(['suspended_at' => null, 'suspended_reason' => null], $logs[1]->before);
        Notification::assertSentTo($account->users()->first(), AccountAccessChanged::class, 2);
        Notification::assertSentTo($coOwner, AccountAccessChanged::class, 2);
    }

    public function test_a_non_admin_cannot_replay_platform_actions(): void
    {
        $account = $this->signedUpAccount();
        $owner = $account->users()->firstOrFail();

        $this->expectException(HttpException::class);
        app(PlatformAccounts::class)->approveLive($owner, $account);
    }

    public function test_the_audit_log_spans_accounts_without_payloads_and_health_renders(): void
    {
        $this->inMode(false, fn () => AuditLog::create([
            'user_email' => 'a@acme.test', 'action' => 'customer.updated', 'object_type' => 'customer', 'object_id' => 'cus_1',
            'before' => ['email' => 'private-before@customer.test'], 'after' => ['email' => 'private-after@customer.test'],
        ]), $this->billingAccount());
        $other = $this->createAccount('Rival');
        $this->inMode(false, fn () => AuditLog::create(['user_email' => 'b@rival.test', 'action' => 'product.created']), $other);

        Filament::setCurrentPanel('platform');
        $this->actingAs($this->platformAdmin());

        Livewire::test(ListPlatformAuditLogs::class)
            ->assertSee('customer.updated')->assertSee('product.created')->assertSee('Acme')->assertSee('Rival')
            ->assertDontSee('private-before@customer.test')->assertDontSee('private-after@customer.test');

        Livewire::test(SystemHealth::class)->assertSee('scheduler')->assertSee('webhooks');
    }
}
