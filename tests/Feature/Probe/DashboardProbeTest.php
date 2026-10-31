<?php

namespace Tests\Feature\Probe;

use App\Billing\Enums\UserRole;
use App\Filament\Pages\TeamSettingsPage;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Event;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardProbeTest extends TestCase
{
    private function actAs(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_team_row_actions_change_the_member_that_was_clicked(): void
    {
        $this->actAs(UserRole::Owner)->update(['name' => 'Zed Owner']);
        $member = fn (string $name) => User::create([
            'name' => $name, 'email' => strtolower($name).'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Viewer,
        ]);
        $amy = $member('Amy');
        $mike = $member('Mike');

        Livewire::test(TeamSettingsPage::class)->callTableAction('changeRole', $mike, ['role' => 'admin']);

        $this->assertSame(UserRole::Admin, $mike->fresh()->role);
        $this->assertSame(UserRole::Viewer, $amy->fresh()->role);
    }

    public function test_dashboard_finalize_requests_payment_like_the_api(): void
    {
        $customer = $this->makeCustomer();
        $draft = $this->withHeaders($this->apiHeaders())->postJson('/v1/invoices', ['customer' => $customer->id])->assertOk()->json('id');
        $this->withHeaders($this->apiHeaders())->postJson("/v1/invoices/{$draft}/add_lines", ['lines' => [['amount' => 2500, 'description' => 'Setup']]])->assertOk();
        $this->actAs(UserRole::Admin);

        Livewire::test(ViewInvoice::class, ['record' => $draft])->callAction('finalize')->assertHasNoActionErrors();

        // POST /v1/invoices/{id}/finalize emits invoice.payment_requested right away (docs/api.md: "requests payment").
        $this->assertTrue(Event::query()->where('type', 'invoice.payment_requested')->where('object_id', $draft)->exists());
    }
}
