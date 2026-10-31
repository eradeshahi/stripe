<?php

namespace Tests\Feature\Security;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\AcceptInvitation;
use App\Models\Account;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Security\TeamInvitationNotification;
use App\Security\TeamInvitations;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class TeamInvitationTest extends TestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['app.url' => 'https://billing.example.test']);
        app(TeamInvitations::class)->invite($this->billingAccount(), 'new@example.com', UserRole::Admin, null);

        Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function ($n) {
            $this->assertStringStartsWith('https://billing.example.test/dashboard/invitations/', $n->url);
            $this->token = basename($n->url);

            return true;
        });
    }

    private function accept(string $password = 'invitee-passphrase-1'): mixed
    {
        return Livewire::test(AcceptInvitation::class, ['token' => $this->token])
            ->fillForm(['name' => 'New Admin', 'password' => $password, 'passwordConfirmation' => $password])
            ->call('accept');
    }

    public function test_the_invitee_sets_their_own_password_once(): void
    {
        $this->assertSame(hash('sha256', $this->token), TeamInvitation::query()->value('token_hash'));

        $this->accept('short')->assertHasFormErrors(['password']);
        $this->accept()->assertHasNoFormErrors()->assertRedirect('/dashboard/login');

        $user = User::query()->where('email', 'new@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('invitee-passphrase-1', $user->password));
        $this->assertSame(UserRole::Admin, $user->roleIn($this->billingAccount()->id));
        $this->assertFalse($user->hasMultiFactor());
        $this->assertTrue($user->requiresMultiFactor(), 'an admin enrolls MFA at first login');

        $this->get('/dashboard/invitations/'.$this->token)->assertOk()->assertSee('invalid, already used or expired');
    }

    public function test_the_invitation_expires_after_72_hours(): void
    {
        $this->travel(73)->hours();

        $this->get('/dashboard/invitations/'.$this->token)->assertOk()->assertSee('invalid, already used or expired');
        $this->assertSame(0, User::query()->where('email', 'new@example.com')->count());
    }

    public function test_an_invitation_stops_working_when_its_inviter_is_no_longer_an_owner(): void
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'owner-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        Notification::fake();
        app(TeamInvitations::class)->invite($this->billingAccount(), 'evil@example.com', UserRole::Owner, $owner);
        Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function ($n) {
            $this->token = basename($n->url);

            return true;
        });
        $this->assertNotNull(app(TeamInvitations::class)->find($this->token));

        $owner->forceFill(['role' => UserRole::Viewer])->save();

        $this->get('/dashboard/invitations/'.$this->token)->assertSee('invalid, already used or expired');
        $this->expectExceptionMessage('invalid or has expired');
        app(TeamInvitations::class)->accept($this->token, 'Evil', 'invitee-passphrase-1');
    }

    public function test_a_new_invitation_replaces_the_pending_one(): void
    {
        $old = $this->token;
        Notification::fake();
        app(TeamInvitations::class)->invite(Account::query()->first(), 'new@example.com', UserRole::Viewer, null);

        $this->get('/dashboard/invitations/'.$old)->assertSee('invalid, already used or expired');
    }
}
