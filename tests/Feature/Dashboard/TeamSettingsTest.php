<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\AcceptInvitation;
use App\Filament\Pages\AccountSettingsPage;
use App\Filament\Pages\TeamSettingsPage;
use App\Filament\Support\TeamManager;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\Security\TeamInvitationNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TeamSettingsTest extends TestCase
{
    private function signIn(UserRole $role, ?string $email = null): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $email ?? $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);

        $this->flushSession();
        $this->actingAs($user);

        return $user;
    }

    public function test_owner_adds_a_viewer_who_cannot_write(): void
    {
        $this->signIn(UserRole::Owner);

        $this->get('/dashboard/team')->assertOk()->assertSee('Add member');

        Notification::fake();
        Livewire::test(TeamSettingsPage::class)
            ->callAction('addMember', ['email' => 'New@Example.com', 'role' => 'viewer'])
            ->assertNotified('Invitation sent');

        $this->assertTrue(AuditLog::query()->where('action', 'team_member.invited')->exists());
        $url = null;
        Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function ($n, $channels, $notifiable) use (&$url) {
            $url = $n->url;

            return $notifiable->routes['mail'] === 'new@example.com';
        });

        $this->flushSession();
        auth()->logout();
        Livewire::test(AcceptInvitation::class, ['token' => basename($url)])
            ->fillForm(['name' => 'Newbie', 'password' => 'a-long-viewer-pass', 'passwordConfirmation' => 'a-long-viewer-pass'])
            ->call('accept')
            ->assertHasNoFormErrors();

        $viewer = User::query()->where('email', 'new@example.com')->firstOrFail();
        $this->assertSame(UserRole::Viewer, $viewer->roleIn($this->billingAccount()->id));
        $this->assertTrue(Gate::forUser($viewer)->denies('billing.write'));
        $this->assertTrue(Gate::forUser($viewer)->denies('account.manage'));

        $this->flushSession();
        $this->actingAs($viewer)->get('/dashboard/team')->assertForbidden();
    }

    public function test_existing_user_is_attached_then_changed_and_removed(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $other = User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret-pass',
            'account_id' => $this->createAccount('Elsewhere')->id, 'role' => UserRole::Owner,
        ]);

        // Someone with a login elsewhere is invited like anyone else: nothing is attached until they accept.
        Livewire::test(TeamSettingsPage::class)
            ->callAction('addMember', ['email' => 'other@example.com', 'role' => 'developer'])
            ->assertNotified('Invitation sent');
        $this->assertNull($other->fresh()->roleIn($this->billingAccount()->id));
        $other->memberships()->attach($this->billingAccount()->id, ['role' => UserRole::Developer->value]);

        Livewire::test(TeamSettingsPage::class)
            ->assertCanSeeTableRecords([$owner, $other])
            ->callTableAction('changeRole', $other, ['role' => 'admin'])
            ->assertTableActionHidden('changeRole', $owner)
            ->assertTableActionHidden('remove', $owner);

        $other->refresh();
        $this->assertSame(UserRole::Admin, $other->roleIn($this->billingAccount()->id));
        $this->assertSame(UserRole::Owner, $other->role);

        Livewire::test(TeamSettingsPage::class)->callTableAction('remove', $other);

        $this->assertNull($other->fresh()->roleIn($this->billingAccount()->id));
        $this->assertNotNull($other->fresh()->account_id);
        $this->assertSame(
            ['team_member.invited', 'team_member.role_changed', 'team_member.removed'],
            AuditLog::query()->oldest('created_at')->pluck('action')->all(),
        );
    }

    public function test_last_owner_and_self_changes_are_refused(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $manager = app(TeamManager::class);

        $refused = function (callable $attempt, string $message) {
            try {
                $attempt();
                $this->fail('Expected the change to be refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        };

        $refused(fn () => $manager->remove($owner), 'your own membership');
        $refused(fn () => $manager->changeRole($owner, UserRole::Viewer), 'your own membership');

        $this->signIn(UserRole::Admin);
        $refused(fn () => $manager->remove($owner), 'at least one owner');
        $refused(fn () => $manager->changeRole($owner, UserRole::Admin), 'at least one owner');

        $this->assertSame(UserRole::Owner, $owner->fresh()->role);
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_second_owner_can_be_removed(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $second = User::create([
            'name' => 'Second', 'email' => 'second@example.com', 'password' => 'secret-pass',
            'account_id' => $this->createAccount('Elsewhere')->id, 'role' => UserRole::Owner,
        ]);
        $second->memberships()->attach($this->billingAccount()->id, ['role' => 'owner']);

        Livewire::test(TeamSettingsPage::class)->callTableAction('remove', $second)->assertNotified('Member removed');

        $this->assertNull($second->fresh()->roleIn($this->billingAccount()->id));
        $this->assertSame(UserRole::Owner, $second->fresh()->role);
        $this->assertSame(UserRole::Owner, $owner->fresh()->role);
    }

    public function test_owner_edits_account_profile_and_admin_is_denied(): void
    {
        $this->signIn(UserRole::Owner);

        $this->get('/dashboard/account')->assertOk();

        Livewire::test(AccountSettingsPage::class)
            ->assertFormSet(['name' => 'Acme'])
            ->fillForm(['name' => 'Acme Inc', 'email' => 'support@acme.test'])
            ->call('save')
            ->assertHasNoFormErrors();

        $account = $this->billingAccount()->fresh();
        $this->assertSame(['Acme Inc', 'support@acme.test'], [$account->name, $account->email]);
        $this->assertTrue(AuditLog::query()->where('action', 'account.updated')->exists());

        Livewire::test(AccountSettingsPage::class)->fillForm(['email' => 'not-an-email'])->call('save')->assertHasFormErrors(['email']);

        $this->signIn(UserRole::Admin);
        $this->get('/dashboard/account')->assertOk();
        Livewire::test(AccountSettingsPage::class)->fillForm(['name' => 'Taken over'])->call('save');
        $this->assertSame('Acme Inc', $this->billingAccount()->fresh()->name);
        $this->get('/dashboard/team')->assertForbidden();
    }
}
