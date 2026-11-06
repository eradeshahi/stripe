<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Filament\Pages\TeamSettingsPage;
use App\Filament\Support\TeamManager;
use App\Models\AuditLog;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Security\TeamInvitationNotification;
use App\Security\TeamInvitations;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TeamInvitationsPageTest extends TestCase
{
    private function member(UserRole $role, string $name): User
    {
        return User::create([
            'name' => $name, 'email' => "{$name}@example.com", 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
    }

    private function signIn(User $user): User
    {
        $this->flushSession();
        $this->actingAs($user);

        return $user;
    }

    /** @return array{0: TeamInvitation, 1: string} the invitation and its emailed token */
    private function invite(User $owner, string $email = 'new@example.com'): array
    {
        $url = null;
        Notification::fake();
        $invitation = app(TeamInvitations::class)->invite($this->billingAccount(), $email, UserRole::Developer, $owner);
        Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function ($n) use (&$url) {
            $url = $n->url;

            return true;
        });

        return [$invitation, basename($url)];
    }

    public function test_pending_invitations_are_listed_with_their_details(): void
    {
        $owner = $this->signIn($this->member(UserRole::Owner, 'owner'));
        $this->invite($owner);
        TeamInvitation::query()->create([
            'account_id' => $this->billingAccount()->id, 'email' => 'old@example.com', 'role' => 'viewer',
            'token_hash' => 'x', 'expires_at' => now()->subHour(),
        ]);

        $this->get('/dashboard/team')->assertOk()
            ->assertSee('Pending invitations')->assertSee('new@example.com')->assertSee('developer')
            ->assertDontSee('old@example.com');
    }

    public function test_revoke_kills_the_link_and_is_audited(): void
    {
        $owner = $this->signIn($this->member(UserRole::Owner, 'owner'));
        [$invitation, $token] = $this->invite($owner);

        Livewire::test(TeamSettingsPage::class)
            ->callAction('revokeInvitation', arguments: ['invitation' => $invitation->id])
            ->assertNotified('Invitation revoked');

        $this->assertNull(app(TeamInvitations::class)->find($token));
        $this->assertCount(0, app(TeamManager::class)->pendingInvitations());
        $this->assertSame('team_member.invitation_revoked', AuditLog::query()->latest('created_at')->first()->action);
    }

    public function test_resend_issues_a_new_token_and_invalidates_the_old(): void
    {
        $owner = $this->signIn($this->member(UserRole::Owner, 'owner'));
        [$invitation, $oldToken] = $this->invite($owner);

        $newToken = null;
        Notification::fake();
        Livewire::test(TeamSettingsPage::class)
            ->callAction('resendInvitation', arguments: ['invitation' => $invitation->id])
            ->assertNotified('Invitation resent');
        Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function ($n) use (&$newToken) {
            $newToken = basename($n->url);

            return true;
        });

        $this->assertNotSame($oldToken, $newToken);
        $this->assertNull(app(TeamInvitations::class)->find($oldToken));
        $found = app(TeamInvitations::class)->find($newToken);
        $this->assertSame('new@example.com', $found->email);
        $this->assertSame(UserRole::Developer, $found->role);
        $this->assertCount(1, app(TeamManager::class)->pendingInvitations());
    }

    public function test_both_actions_need_a_recent_password_confirmation(): void
    {
        $owner = $this->member(UserRole::Owner, 'owner');
        [$invitation] = $this->invite($owner);
        $this->signIn($owner);
        session()->flush();

        foreach (['revokeInvitation', 'resendInvitation'] as $method) {
            try {
                app(TeamManager::class)->$method($invitation);
                $this->fail("{$method} ran without a password confirmation.");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertCount(1, app(TeamManager::class)->pendingInvitations());
    }

    public function test_admins_are_denied_and_other_accounts_invitations_are_not_found(): void
    {
        $owner = $this->member(UserRole::Owner, 'owner');
        $this->invite($owner);

        $this->signIn($this->member(UserRole::Admin, 'admin'));
        $this->get('/dashboard/team')->assertForbidden();

        $rival = $this->createAccount('Rival');
        $foreign = TeamInvitation::query()->create([
            'account_id' => $rival->id, 'email' => 'x@example.com', 'role' => 'viewer',
            'token_hash' => 'y', 'expires_at' => now()->addDay(),
        ]);

        $this->signIn($owner);
        try {
            Livewire::test(TeamSettingsPage::class)->callAction('revokeInvitation', arguments: ['invitation' => $foreign->id]);
        } catch (ModelNotFoundException) {
        }

        $this->assertNull($foreign->fresh()->revoked_at);
    }

    public function test_the_last_owner_check_runs_on_fresh_state_not_the_loaded_models(): void
    {
        $actor = $this->signIn($this->member(UserRole::Owner, 'actor'));
        $other = $this->member(UserRole::Owner, 'other');

        // The other owner demoted the actor at the same instant, and this request's copy of "other" is out of date.
        User::query()->whereKey($actor->id)->update(['role' => 'admin']);
        $stale = User::query()->find($other->id)->forceFill(['role' => UserRole::Admin])->syncOriginal();

        foreach (['changeRole', 'remove'] as $method) {
            try {
                $method === 'remove'
                    ? app(TeamManager::class)->remove($stale)
                    : app(TeamManager::class)->changeRole($stale, UserRole::Viewer);
                $this->fail("{$method} removed the last owner.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString('at least one owner', $e->getMessage());
            }
        }

        $this->assertSame(UserRole::Owner, $other->fresh()->role);
    }
}
