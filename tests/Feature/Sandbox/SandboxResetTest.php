<?php

namespace Tests\Feature\Sandbox;

use App\Billing\Enums\UserRole;
use App\Billing\Services\SandboxReset;
use App\Filament\Pages\SandboxSettingsPage;
use App\Models\Account;
use App\Models\BillingPortalConfiguration;
use App\Models\ReportRun;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class SandboxResetTest extends TestCase
{
    private function rows(string $table, Account $account, bool $livemode): int
    {
        return DB::table($table)->where('account_id', $account->id)->where('livemode', $livemode)->count();
    }

    /** A bit of everything in one mode: services, API calls (events, logs, idempotency keys) and a report file. */
    private function fillMode(bool $livemode, ?Account $account = null): void
    {
        $this->inMode($livemode, function (): void {
            $product = $this->makeProduct();
            $subscription = $this->makeSubscription(null, $this->makePrice(['product' => $product]));
            BillingPortalConfiguration::create(['name' => 'Portal', 'default_flag' => true, 'active' => true, 'features' => [
                'subscription_update' => ['enabled' => true, 'default_allowed_updates' => ['price'], 'products' => [['product' => $product->id, 'prices' => [$subscription->items()->first()->price_id]]]],
            ]]);
            ReportRun::create(['report_type' => 'mrr', 'parameters' => [], 'status' => ReportRun::SUCCEEDED, 'file_path' => 'runs/'.uniqid().'.csv']);
        }, $account);

        $this->withHeaders($this->apiHeaders($livemode, $account) + ['Idempotency-Key' => uniqid()])
            ->postJson('/v1/customers', ['email' => 'api@example.com'])->assertOk();
    }

    public function test_reset_wipes_only_this_accounts_test_data_and_keeps_its_setup(): void
    {
        Storage::fake('reports');
        $account = $this->billingAccount();
        $other = $this->createAccount();
        $this->fillMode(false);
        $this->fillMode(true);
        $this->fillMode(false, $other);
        $this->withHeaders($this->apiHeaders())->postJson('/v1/webhook_endpoints', ['url' => 'https://example.com/hook', 'enabled_events' => ['*']])->assertOk();
        $file = DB::table('report_runs')->where('account_id', $account->id)->where('livemode', false)->value('file_path');
        Storage::disk('reports')->put($file, 'csv');

        $tables = array_column(SandboxReset::tables(), 'table');
        $live = array_map(fn ($t) => $this->rows($t, $account, true), $tables);
        $others = array_map(fn ($t) => $this->rows($t, $other, false), $tables);
        $this->assertGreaterThan(0, $this->rows('customers', $account, false));
        $this->assertNotContains('api_keys', $tables);

        $deleted = app(SandboxReset::class)->reset($account);

        $this->assertGreaterThan(10, array_sum($deleted));
        foreach ($tables as $table) {
            $this->assertSame(0, $this->rows($table, $account, false), "{$table} still has test rows");
        }
        $this->assertSame($live, array_map(fn ($t) => $this->rows($t, $account, true), $tables), 'live data changed');
        $this->assertSame($others, array_map(fn ($t) => $this->rows($t, $other, false), $tables), 'another account changed');
        $this->assertFalse(Storage::disk('reports')->exists($file));
        $this->assertNotNull($account->fresh()->sandbox_reset_at);

        // Setup survives; a kept portal configuration no longer names the deleted products.
        $this->assertSame(1, $this->rows('webhook_endpoints', $account, false));
        $portal = $this->inMode(false, fn () => BillingPortalConfiguration::query()->firstOrFail());
        $this->assertSame([[], false], [$portal->features['subscription_update']['products'], $portal->features['subscription_update']['enabled']]);
        $this->assertNotEmpty($this->inMode(true, fn () => BillingPortalConfiguration::query()->firstOrFail())->features['subscription_update']['products']);

        // The kept test key keeps working and numbering starts again.
        $this->withHeaders($this->apiHeaders())->postJson('/v1/customers', ['email' => 'after@example.com'])->assertOk();
        $this->assertSame('INV-000001', $this->inMode(false, fn () => $this->makeSubscription()->latestInvoice->number));
    }

    public function test_schedule_follows_the_platform_default_unless_the_account_picks_an_allowed_interval(): void
    {
        config(['billing.sandbox.reset' => 'weekly', 'billing.sandbox.choices' => ['never', 'monthly']]);
        $account = $this->billingAccount();
        $sandbox = app(SandboxReset::class);
        $this->makeCustomer();

        $this->assertEquals($account->created_at->addWeek(), $sandbox->nextResetAt($account));
        $this->travelTo(now()->addDays(6));
        $this->artisan('billing:sandbox:reset')->assertSuccessful();
        $this->assertSame(1, $this->rows('customers', $account, false));

        $this->travelTo(now()->addDays(2));
        $this->artisan('billing:sandbox:reset')->assertSuccessful();
        $this->assertSame(0, $this->rows('customers', $account, false));
        $this->assertEquals(now()->addWeek()->getTimestamp(), $sandbox->nextResetAt($account->fresh())->getTimestamp());

        $account->forceFill(['settings' => ['sandbox_reset' => 'monthly']])->save();
        $this->assertSame('monthly', $sandbox->interval($account));
        $account->forceFill(['settings' => ['sandbox_reset' => 'daily']])->save(); // not offered by the platform
        $this->assertSame('weekly', $sandbox->interval($account));
        $account->forceFill(['settings' => ['sandbox_reset' => 'never']])->save();
        $this->assertNull($sandbox->nextResetAt($account));

        config(['billing.sandbox.reset' => '10']);
        $account->refresh()->forceFill(['settings' => []])->save();
        $this->assertEquals($account->sandbox_reset_at->addDays(10), $sandbox->nextResetAt($account));

        $lock = Cache::lock("sandbox-reset:{$account->id}", 60);
        $this->assertTrue($lock->get());
        $this->assertNull($sandbox->reset($account));
        $lock->release();
    }

    public function test_owner_sets_the_schedule_and_resets_from_the_dashboard(): void
    {
        $owner = User::create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Owner,
        ]);
        $this->actingAs($owner);
        $this->makeCustomer();

        $this->get('/dashboard/sandbox')->assertOk()->assertSee('Next reset');
        $this->get('/dashboard')->assertSee('Test mode is a sandbox');

        Livewire::test(SandboxSettingsPage::class)->fillForm(['interval' => 'weekly'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('weekly', $this->billingAccount()->fresh()->settings['sandbox_reset']);

        // An old account that picks a schedule is not due at once: the interval counts from the change.
        $this->billingAccount()->forceFill(['created_at' => now()->subYear(), 'sandbox_schedule_from' => null, 'settings' => []])->save();
        Livewire::test(SandboxSettingsPage::class)->fillForm(['interval' => 'weekly'])->call('save')->assertHasNoFormErrors();
        $this->assertFalse(app(SandboxReset::class)->isDue($this->billingAccount()->fresh()));

        Livewire::test(SandboxSettingsPage::class)->callAction('resetNow')->assertNotified();
        $this->assertSame(0, $this->rows('customers', $this->billingAccount(), false));
        $this->assertDatabaseHas('audit_logs', ['action' => 'sandbox.reset']);

        $viewer = User::create([
            'name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => UserRole::Viewer,
        ]);
        $this->actingAs($viewer);
        Livewire::test(SandboxSettingsPage::class)->assertForbidden();
    }
}
