<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Services\InvoiceService;
use App\Billing\Services\TestClockService;
use App\Billing\Support\Clock;
use App\Filament\Resources\TestClocks\Pages\ListTestClocks;
use App\Filament\Resources\TestClocks\Pages\ViewTestClock;
use App\Filament\Resources\TestClocks\RelationManagers\CustomersRelationManager;
use App\Models\Customer;
use App\Models\Subscription;
use App\Models\TestClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\TestCase;

class TestClocksScreenTest extends TestCase
{
    private const START = '2025-01-15 12:00:00';

    private function signIn(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);

        $this->actingAs($user);

        return $user;
    }

    private function clock(): TestClock
    {
        return app(TestClockService::class)->create(CarbonImmutable::parse(self::START), 'Renewals');
    }

    private function clockedSubscription(TestClock $clock): Subscription
    {
        return app(Clock::class)->at($clock->frozen_time, function () use ($clock): Subscription {
            $customer = $this->makeCustomer(['test_clock_id' => $clock->id]);

            return $this->makeSubscription($customer);
        });
    }

    public function test_developer_creates_advances_and_deletes_a_clock(): void
    {
        $this->signIn(UserRole::Developer);
        $this->get('/dashboard/test-clocks')->assertOk();

        Livewire::test(ListTestClocks::class)
            ->callAction('createClock', ['name' => 'Dunning run', 'frozen_time' => self::START]);

        $clock = TestClock::query()->firstOrFail();
        $this->assertSame([self::START, 'ready'], [$clock->frozen_time->format('Y-m-d H:i:s'), $clock->status]);

        $subscription = $this->clockedSubscription($clock);
        $periodEnd = $subscription->current_period_end;
        app(InvoiceService::class)->markPaid($subscription->latestInvoice, outOfBand: true);

        Livewire::test(ListTestClocks::class)
            ->assertCanSeeTableRecords([$clock])
            ->assertTableColumnStateSet('customers_count', 1, $clock)
            ->callTableAction('advance', $clock, ['frozen_time' => '2025-02-20 12:00:00'])
            ->assertNotified('Test clock advanced');

        $this->assertSame('2025-02-20 12:00:00', $clock->fresh()->frozen_time->format('Y-m-d H:i:s'));
        $this->assertTrue($subscription->fresh()->current_period_end->greaterThan($periodEnd));

        Livewire::test(ListTestClocks::class)->callTableAction('delete', $clock);

        $this->assertSame(0, TestClock::query()->count());
        $this->assertSame(0, Customer::query()->count());
    }

    public function test_view_page_lists_attached_customers_with_subscription_status(): void
    {
        $this->signIn(UserRole::Viewer);
        $clock = $this->clock();
        $subscription = $this->clockedSubscription($clock);

        $this->get("/dashboard/test-clocks/{$clock->id}")->assertOk()->assertSee('Renewals');

        Livewire::test(CustomersRelationManager::class, ['ownerRecord' => $clock, 'pageClass' => ViewTestClock::class])
            ->assertCanSeeTableRecords([$subscription->customer])
            ->assertSee($subscription->id)
            ->assertSee('active');
    }

    public function test_advancing_to_a_past_time_is_refused_and_viewers_cannot_mutate(): void
    {
        $this->signIn(UserRole::Developer);
        $clock = $this->clock();

        Livewire::test(ViewTestClock::class, ['record' => $clock->id])
            ->callAction('advance', ['frozen_time' => '2025-01-10 12:00:00']);
        $this->assertSame(self::START, $clock->fresh()->frozen_time->format('Y-m-d H:i:s'));

        $this->signIn(UserRole::Viewer);

        Livewire::test(ListTestClocks::class)
            ->assertActionHidden('createClock')
            ->assertTableActionHidden('advance', $clock)
            ->assertTableActionHidden('delete', $clock);
    }

    public function test_resource_is_hidden_in_live_mode(): void
    {
        $user = $this->signIn(UserRole::Owner);
        $this->get('/dashboard/test-clocks')->assertOk();

        $user->update(['dashboard_livemode' => true]);

        $this->get('/dashboard/test-clocks')->assertForbidden();
    }
}
