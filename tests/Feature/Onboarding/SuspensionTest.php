<?php

namespace Tests\Feature\Onboarding;

use App\Billing\Enums\UserRole;
use App\Billing\Services\BillingEngine;
use App\Billing\Services\PlatformAccounts;
use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\BillingContext;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Invoice;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Security\PasswordConfirmation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SuspensionTest extends TestCase
{
    private function suspend(): void
    {
        $admin = User::create(['name' => 'Ops', 'email' => 'ops@platform.test', 'password' => 'secret-pass']);
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(PasswordConfirmation::class)->markConfirmed();

        app(PlatformAccounts::class)->suspend($admin, $this->billingAccount(), 'Policy violation');
    }

    public function test_suspending_an_account_rejects_its_api_keys_until_restored(): void
    {
        $test = $this->apiHeaders();
        $live = $this->apiHeaders(true);
        $this->getJson('/v1/customers', $test)->assertOk();

        $this->suspend();

        foreach ([$test, $live] as $headers) {
            $this->getJson('/v1/customers', $headers)->assertForbidden()
                ->assertJsonPath('error.code', 'account_suspended');
            $this->postJson('/v1/customers', ['email' => 'x@example.com'], $headers)->assertForbidden();
        }

        $admin = User::query()->where('email', 'ops@platform.test')->firstOrFail();
        app(PlatformAccounts::class)->unsuspend($admin, $this->billingAccount()->fresh());
        $this->getJson('/v1/customers', $test)->assertOk();
    }

    public function test_the_dashboard_is_read_only_with_a_banner_while_suspended(): void
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@acme.test', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        $this->actingAs($owner);
        $this->assertTrue(Gate::allows('billing.write'));

        $this->suspend();
        $this->billingAccount()->refresh();

        $this->get('/dashboard')->assertOk()->assertSee('This account is suspended')->assertSee('Policy violation');
        foreach (['billing.write', 'developers.write', 'settings.write', 'account.manage'] as $ability) {
            $this->assertFalse(Gate::allows($ability), $ability);
        }
        $this->get('/dashboard/customers')->assertOk();
        Livewire::test(ListCustomers::class)->assertActionHidden('create');
    }

    public function test_billing_and_webhooks_keep_running_for_a_suspended_account(): void
    {
        Queue::fake();
        $subscription = $this->makeSubscription();
        app(WebhookEndpointService::class)->create(['url' => 'https://hooks.example.com/billing', 'enabled_events' => ['*']]);

        $this->suspend();
        $this->travel(32)->days();
        app(BillingContext::class)->clear();
        app(BillingEngine::class)->run();

        $renewed = $this->inMode(false, fn () => $subscription->fresh());
        $this->assertTrue($renewed->current_period_end->gt($subscription->current_period_end));
        $this->assertSame(2, $this->inMode(false, fn () => Invoice::query()->count()));
        $this->assertGreaterThan(0, WebhookDelivery::query()->withoutGlobalScopes()->count());
    }
}
