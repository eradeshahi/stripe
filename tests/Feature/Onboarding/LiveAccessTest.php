<?php

namespace Tests\Feature\Onboarding;

use App\Billing\Enums\UserRole;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\OnboardingChecklist;
use App\Billing\Services\SignupService;
use App\Billing\Support\BillingContext;
use App\Filament\Widgets\Overview\OnboardingChecklistWidget;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\LiveAccessRequested;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LiveAccessTest extends TestCase
{
    private function lockedAccount(): Account
    {
        return app(SignupService::class)->register('Ada', 'ada@engines.test', 'Engines', 'correct horse battery')->account;
    }

    public function test_live_keys_cannot_be_created_until_approved(): void
    {
        $account = $this->lockedAccount();

        try {
            ApiKey::issue($account, true);
            $this->fail('A live key was issued to a locked account.');
        } catch (BillingException $e) {
            $this->assertSame('live_mode_not_enabled', $e->errorCode);
            $this->assertSame(403, $e->status);
        }

        $account->forceFill(['live_enabled' => true])->save();
        $this->assertStringStartsWith('sk_live_', ApiKey::issue($account, true)->plaintext);
    }

    public function test_live_api_requests_are_refused_while_locked_but_test_mode_works(): void
    {
        $account = $this->createAccount('Approved Co');
        $live = $this->apiHeaders(true, $account);
        $test = $this->apiHeaders(false, $account);
        $this->getJson('/v1/customers', $live)->assertOk();

        $account->forceFill(['live_enabled' => false])->save();

        $this->getJson('/v1/customers', $live)->assertForbidden()->assertJsonPath('error.code', 'live_mode_not_enabled');
        $this->getJson('/v1/customers', $test)->assertOk();

        $account->forceFill(['live_enabled' => true])->save();
        $this->getJson('/v1/customers', $live)->assertOk();
    }

    public function test_the_dashboard_stays_in_test_mode_for_a_locked_account(): void
    {
        $user = $this->lockedAccount()->users()->firstOrFail();
        $user->markEmailAsVerified();

        $this->actingAs($user)->get('/dashboard')->assertOk()->assertSeeText('Live (locked)');
        $this->post('/dashboard/context/mode', ['mode' => 'live'])->assertRedirect();
        $this->assertFalse($user->fresh()->dashboard_livemode);

        $user->forceFill(['dashboard_livemode' => true])->save();
        $this->get('/dashboard/api-keys')->assertOk()->assertSee('Default secret key');

        $user->account->forceFill(['live_enabled' => true])->save();
        $this->get('/dashboard/api-keys')->assertOk()->assertDontSee('Default secret key');
    }

    public function test_checklist_completion_is_computed_from_data_and_live_access_can_be_requested(): void
    {
        $account = $this->lockedAccount();
        $owner = $account->users()->firstOrFail();
        $checklist = app(OnboardingChecklist::class);
        $done = fn () => collect($checklist->steps($account))->pluck('done', 'key')->all();

        $this->assertSame(
            ['catalog' => false, 'webhook' => false, 'api_key' => false, 'test_clock' => false, 'live_access' => false],
            $done(),
        );

        $this->inMode(false, fn () => $this->makePrice(), $account);
        $this->assertTrue($done()['catalog']);

        $this->assertFalse($done()['api_key']);
        ApiKey::issue($account, false, name: 'Second key');
        $this->assertTrue($done()['api_key']);

        $headers = ['Authorization' => 'Bearer '.ApiKey::issue($account, false)->plaintext];
        $clock = $this->postJson('/v1/test_helpers/test_clocks', ['frozen_time' => now()->getTimestamp()], $headers)->assertOk()->json('id');
        $customer = $this->postJson('/v1/customers', ['email' => 'c@example.com', 'test_clock' => $clock], $headers)->assertOk()->json('id');
        $price = $this->inMode(false, fn () => $this->makePrice(), $account);
        $this->assertFalse($done()['test_clock']);
        $this->postJson('/v1/subscriptions', [
            'customer' => $customer, 'items' => [['price' => $price->id]], 'payment_behavior' => 'allow_incomplete',
        ], $headers)->assertOk();
        $this->assertTrue($done()['test_clock']);

        Notification::fake();
        $platformAdmin = User::create(['name' => 'Ops', 'email' => 'ops@platform.test', 'password' => 'secret-pass']);
        $platformAdmin->forceFill(['is_platform_admin' => true])->save();
        $owner->markEmailAsVerified();
        $this->actingAs($owner->fresh());
        app(BillingContext::class)->activate($account, false);
        Livewire::test(OnboardingChecklistWidget::class)->assertSee('Request access')->call('requestLiveAccess')->assertSee('Awaiting approval');
        $checklist->requestLive($account->fresh(), $owner);
        $checklist->requestLive($account, $owner);

        $this->assertNotNull($account->fresh()->live_requested_at);
        $this->assertFalse($account->fresh()->live_enabled);
        $this->assertTrue($done()['live_access']);
        $this->assertSame(1, AuditLog::query()->withoutGlobalScopes()->where('action', 'account.live_access_requested')->count());
        Notification::assertSentTo($platformAdmin, LiveAccessRequested::class, 1);
        Notification::assertNotSentTo($owner, LiveAccessRequested::class);
    }

    public function test_only_owners_request_live_access_and_old_accounts_do_not_see_the_checklist(): void
    {
        $account = $this->lockedAccount();
        $viewer = User::create([
            'name' => 'View', 'email' => 'viewer@engines.test', 'password' => 'secret-pass',
            'account_id' => $account->id, 'role' => UserRole::Viewer,
        ]);

        app(BillingContext::class)->activate($account, false);
        $this->actingAs($viewer);
        Livewire::test(OnboardingChecklistWidget::class)->assertSee('Get started')->assertDontSee('Request access');
        $this->expectException(HttpException::class);
        app(OnboardingChecklist::class)->requestLive($account, $viewer);
    }

    public function test_the_checklist_is_hidden_after_the_window_unless_live_access_can_still_be_requested(): void
    {
        $account = $this->lockedAccount();
        $owner = $account->users()->firstOrFail();
        $checklist = app(OnboardingChecklist::class);
        $this->assertTrue($checklist->applies($account));

        $this->travel(31)->days();
        $this->assertTrue($checklist->applies($account), 'An old locked account must keep a way to request live access.');

        Notification::fake();
        $owner->memberships()->attach($this->billingAccount()->id, ['role' => UserRole::Owner->value]);
        app(BillingContext::class)->activate($this->billingAccount(), false);
        try {
            $checklist->requestLive($account, $owner);
            $this->fail('A request was accepted for an account other than the active one.');
        } catch (HttpException) {
            $this->assertNull($account->fresh()->live_requested_at);
        }

        app(BillingContext::class)->activate($account, false);
        $checklist->requestLive($account, $owner);
        $this->assertFalse($checklist->applies($account->fresh()));

        $this->assertFalse($checklist->applies($this->billingAccount()));
    }

    public function test_the_admin_email_escapes_signup_supplied_markdown(): void
    {
        $account = $this->lockedAccount();
        $account->forceFill(['name' => 'Acme [verify here](https://evil.test)'])->save();
        $requester = $account->users()->firstOrFail();

        $mail = (string) (new LiveAccessRequested($account, $requester))->toMail($requester)->render();

        $this->assertStringNotContainsString('href="https://evil.test"', $mail);
        $this->assertStringContainsString('[verify here]', html_entity_decode($mail));
    }
}
