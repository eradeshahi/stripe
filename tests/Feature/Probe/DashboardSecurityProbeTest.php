<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\UserRole;
use App\Filament\Pages\TeamSettingsPage;
use App\Models\User;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardSecurityProbeTest extends TestCase
{
    public function test_a_member_can_replace_the_password_the_owner_issued(): void
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        $this->actingAs($owner);
        Livewire::test(TeamSettingsPage::class)
            ->callAction('addMember', ['email' => 'dev@example.com', 'name' => 'Dev', 'role' => 'developer']);

        // The owner saw the member's password once; the member needs a way to rotate it (profile / password change).
        $member = User::query()->where('email', 'dev@example.com')->firstOrFail();
        $this->actingAs($member);
        $url = Filament::getPanel('dashboard')->getProfileUrl();

        $this->assertNotNull($url, 'The dashboard offers no way for a user to change their password.');
        $this->get($url)->assertOk();

        $member->update(['password' => 'issued-pass']);
        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'my-own-pass', 'passwordConfirmation' => 'my-own-pass', 'currentPassword' => 'issued-pass'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue(Hash::check('my-own-pass', $member->fresh()->password));
    }
}
