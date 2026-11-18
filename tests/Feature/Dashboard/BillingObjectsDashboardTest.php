<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Billing\Services\BillingMeterService;
use App\Billing\Services\ScheduleManager;
use App\Filament\Resources\Meters\MeterResource;
use App\Filament\Resources\Meters\Pages\ListMeters;
use App\Filament\Resources\Meters\Widgets\MeterUsageChart;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\SubscriptionOperator;
use App\Filament\Resources\SubscriptionSchedules\Pages\ListSubscriptionSchedules;
use App\Filament\Resources\SubscriptionSchedules\Pages\ViewSubscriptionSchedule;
use App\Models\AuditLog;
use App\Models\BillingMeter;
use App\Models\Event;
use App\Models\InvoiceItem;
use App\Models\MeterEvent;
use App\Models\SubscriptionSchedule;
use App\Models\User;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BillingObjectsDashboardTest extends TestCase
{
    private function login(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_subscriptions_list_filters_by_status_and_is_account_scoped(): void
    {
        $this->login(UserRole::Admin);
        $active = $this->makeSubscription();
        $canceled = $this->makeSubscription(options: []);
        $canceled->update(['status' => SubscriptionStatus::Canceled]);
        $rival = $this->createAccount('Rival');
        $foreign = $this->inMode(false, fn () => $this->makeSubscription(), $rival);

        $this->get('/dashboard/subscriptions')->assertOk();

        Livewire::test(ListSubscriptions::class)
            ->assertCanSeeTableRecords([$active, $canceled])
            ->assertCanNotSeeTableRecords([$foreign])
            ->set('activeTab', 'canceled')
            ->assertCanSeeTableRecords([$canceled])
            ->assertCanNotSeeTableRecords([$active]);
    }

    public function test_admin_changes_quantity_with_preview_and_cancels(): void
    {
        $admin = $this->login(UserRole::Admin);
        $subscription = $this->makeSubscription();
        $item = $subscription->items()->first();
        $this->travelTo(now()->addDays(10));
        $this->actingAs($admin); // a fresh sign-in: the earlier session has timed out

        $this->get("/dashboard/subscriptions/{$subscription->id}")->assertOk()->assertSee('Upcoming invoice');

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id]);
        $page->mountAction('changePlan')
            ->assertActionDataSet(['proration' => 'create_prorations'])
            ->fillForm(['item' => $item->id, 'price' => $item->price_id, 'quantity' => 5])
            ->assertMountedActionModalSee('Proration adjustment');

        $preview = app(SubscriptionOperator::class)
            ->previewChange($subscription, $item->id, $item->price_id, 5, 'create_prorations');
        $this->assertGreaterThan(0, $preview['prorations']);
        $this->assertSame(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->count(), 'preview must roll back');
        $this->assertSame(1, $item->fresh()->quantity);

        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(5, $item->fresh()->quantity);
        $this->assertGreaterThan(0, InvoiceItem::query()->where('subscription_id', $subscription->id)->count());

        $page->callAction('cancel', ['when' => 'period_end']);
        $this->assertTrue($subscription->fresh()->cancel_at_period_end);
        $page->callAction('keep');
        $this->assertFalse($subscription->fresh()->cancel_at_period_end);

        $page->callAction('pauseCollection', ['behavior' => 'keep_as_draft']);
        $this->assertTrue($subscription->fresh()->isCollectionPaused());
        $page->callAction('resumeCollection');
        $this->assertFalse($subscription->fresh()->isCollectionPaused());

        $page->callAction('cancel', ['when' => 'now', 'invoice_now' => false]);
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->fresh()->status);

        $actions = AuditLog::query()->where('user_id', $admin->id)->pluck('action')->all();
        foreach (['subscription.item_changed', 'subscription.cancel_scheduled', 'subscription.collection_paused', 'subscription.canceled'] as $expected) {
            $this->assertContains($expected, $actions);
        }
        $this->assertTrue(Event::query()->where('type', 'customer.subscription.deleted')->exists());
    }

    public function test_viewer_cannot_run_subscription_actions(): void
    {
        $this->login(UserRole::Viewer);
        $subscription = $this->makeSubscription();

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id]);

        foreach (['cancel', 'changePlan', 'pauseCollection'] as $action) {
            $page->assertActionHidden($action);
        }

        $this->expectException(HttpException::class);
        app(SubscriptionOperator::class)->cancelNow($subscription, false, false, null, null);
    }

    public function test_schedules_list_view_and_release(): void
    {
        $this->login(UserRole::Admin);
        $price = $this->makePrice();
        $schedule = app(ScheduleManager::class)->create($this->makeCustomer(), [
            'start_date' => 'now',
            'phases' => [['items' => [['price' => $price->id, 'quantity' => 2]], 'iterations' => 3]],
        ]);

        $this->get('/dashboard/subscription-schedules')->assertOk();
        $this->get("/dashboard/subscription-schedules/{$schedule->id}")->assertOk()->assertSee('Phase 1');

        Livewire::test(ListSubscriptionSchedules::class)->assertCanSeeTableRecords([$schedule]);

        Livewire::test(ViewSubscriptionSchedule::class, ['record' => $schedule->id])
            ->assertActionVisible('release')
            ->callAction('release');

        $this->assertSame(SubscriptionSchedule::RELEASED, $schedule->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'subscription_schedule.released', 'object_id' => $schedule->id]);
    }

    public function test_viewer_cannot_mutate_schedules(): void
    {
        $this->login(UserRole::Viewer);
        $price = $this->makePrice();
        $schedule = app(ScheduleManager::class)->create($this->makeCustomer(), [
            'start_date' => 'now',
            'phases' => [['items' => [['price' => $price->id]], 'iterations' => 1]],
        ]);

        Livewire::test(ViewSubscriptionSchedule::class, ['record' => $schedule->id])
            ->assertActionHidden('release')
            ->assertActionHidden('cancel');
    }

    public function test_meters_list_create_toggle_and_chart(): void
    {
        $this->login(UserRole::Admin);

        Livewire::test(ListMeters::class)
            ->callAction('createMeter', [
                'display_name' => 'API calls', 'event_name' => 'api_call', 'aggregation' => 'sum',
                'customer_key' => 'customer_id', 'value_key' => 'value',
            ]);

        $meter = BillingMeter::query()->where('event_name', 'api_call')->firstOrFail();
        $customer = $this->makeCustomer();
        foreach ([3, 4] as $i => $value) {
            MeterEvent::create([
                'billing_meter_id' => $meter->id, 'customer_id' => $customer->id, 'event_name' => 'api_call',
                'identifier' => "e{$i}", 'value' => $value, 'payload' => [], 'timestamp' => now()->subHours($i),
            ]);
        }

        $this->get('/dashboard/meters')->assertOk()->assertSee('API calls');
        $this->get("/dashboard/meters/{$meter->id}")->assertOk();

        $chart = Livewire::test(MeterUsageChart::class, ['record' => $meter]);
        $instance = $chart->instance();
        $data = (new \ReflectionMethod($instance, 'getData'))->invoke($instance);
        $this->assertSame(7.0, array_sum($data['datasets'][0]['data']));
        $this->assertCount(30, $data['labels']);

        Livewire::test(ListMeters::class)->callTableAction('toggle', $meter);
        $this->assertSame('inactive', $meter->fresh()->status);

        $this->assertSame(['billing_meter.created', 'billing_meter.deactivated'], AuditLog::query()->orderBy('id')->pluck('action')->filter(fn ($a) => str_starts_with($a, 'billing_meter'))->values()->all());
    }

    public function test_viewer_cannot_mutate_meters(): void
    {
        $this->login(UserRole::Viewer);
        $meter = app(BillingMeterService::class)->create([
            'display_name' => 'M', 'event_name' => 'm', 'default_aggregation' => ['formula' => 'count'],
        ]);

        Livewire::test(ListMeters::class)
            ->assertActionHidden('createMeter')
            ->assertTableActionHidden('toggle', $meter);

        $this->expectException(HttpException::class);
        MeterResource::mutate('deactivated', $meter, 'x', fn ($s, $m) => $s->deactivate($m));
    }
}
