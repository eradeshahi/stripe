<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\UserRole;
use App\Filament\Auth\EditProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardSecurityProbeTest extends TestCase
{
    public function test_a_member_can_replace_their_password_with_the_current_one(): void
    {
        $member = User::create([
            'name' => 'Dev', 'email' => 'dev@example.com', 'password' => 'issued-password-1',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Developer,
        ]);
        $this->actingAs($member);
        $url = Filament::getPanel('dashboard')->getProfileUrl();

        $this->assertNotNull($url, 'The dashboard offers no way for a user to change their password.');
        $this->get($url)->assertOk();

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'my-own-passphrase', 'passwordConfirmation' => 'my-own-passphrase', 'currentPassword' => 'wrong-password'])
            ->call('save')
            ->assertHasFormErrors(['currentPassword']);

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'my-own-passphrase', 'passwordConfirmation' => 'my-own-passphrase', 'currentPassword' => 'issued-password-1'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue(Hash::check('my-own-passphrase', $member->fresh()->password));
    }
}
