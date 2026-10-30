<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Enums\UserRole;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\SubscriptionOperator;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\Discount;
use App\Models\SubscriptionSchedule;
use App\Models\User;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SubscriptionActionsTest extends TestCase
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

    public function test_admin_creates_a_subscription_from_the_list_and_the_customer_screen(): void
    {
        $admin = $this->login(UserRole::Admin);
        $customer = $this->makeCustomer();
        $price = $this->makePrice();
        $coupon = Coupon::create(['name' => 'Ten off', 'percent_off' => 10, 'duration' => 'forever']);

        Livewire::test(ListSubscriptions::class)
            ->callAction('createSubscription', [
                'customer' => $customer->id,
                'items' => [['price' => $price->id, 'quantity' => 3]],
                'collection_method' => 'send_invoice',
                'days_until_due' => 14,
                'trial' => 'days',
                'trial_period_days' => 7,
                'discount' => "coupon:{$coupon->public_id}",
                'metadata' => ['source' => 'dashboard'],
            ])
            ->assertHasNoActionErrors();

        $subscription = $customer->subscriptions()->firstOrFail();
        $this->assertSame(SubscriptionStatus::Trialing, $subscription->status);
        $this->assertSame(3, $subscription->items->first()->quantity);
        $this->assertSame(14, $subscription->days_until_due);
        $this->assertSame(['source' => 'dashboard'], $subscription->metadata);
        $this->assertTrue($subscription->discounts()->subscriptionLevel()->exists());
        $this->assertContains('subscription.created', AuditLog::query()->where('user_id', $admin->id)->pluck('action')->all());

        Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->callTableAction('createSubscription', data: [
                'items' => [['price' => $price->id, 'quantity' => 1]],
                'collection_method' => 'charge_automatically',
                'payment_behavior' => 'default_incomplete',
                'trial' => 'none',
            ]);

        $this->assertSame(SubscriptionStatus::Incomplete, $customer->subscriptions()->latest('created_at')->latest('id')->first()->status);
    }

    public function test_end_trial_cancel_on_date_items_discount_and_schedule(): void
    {
        $this->login(UserRole::Admin);
        $price = $this->makePrice();
        $other = $this->makePrice(['unit_amount' => 2500]);
        $subscription = $this->makeSubscription(items: $price, options: ['trial_period_days' => 5]);
        $coupon = Coupon::create(['name' => 'Ten off', 'percent_off' => 10, 'duration' => 'forever']);

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id]);

        $page->callAction('endTrial');
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
        $page->assertActionHidden('endTrial');

        $at = now()->addDays(40);
        $page->callAction('cancelAt', ['cancel_at' => $at->toDateTimeString()]);
        $this->assertSame($at->getTimestamp(), $subscription->fresh()->cancel_at->getTimestamp());
        $this->assertFalse($subscription->fresh()->cancel_at_period_end);

        $page->callAction('applyDiscount', ['discount' => "coupon:{$coupon->public_id}"]);
        $this->assertSame(1, Discount::query()->subscriptionLevel()->where('subscription_id', $subscription->id)->count());
        $page->callAction('removeDiscount');
        $this->assertSame(0, Discount::query()->subscriptionLevel()->where('subscription_id', $subscription->id)->count());

        $page->callAction('addItem', ['price' => $other->id, 'quantity' => 2, 'proration' => 'none']);
        $this->assertSame(2, $subscription->items()->count());
        $page->callAction('removeItem', ['item' => $subscription->items()->where('price_id', $other->id)->first()->id, 'proration' => 'none']);
        $this->assertSame(1, $subscription->items()->count());

        $page->callAction('editMetadata', ['metadata' => ['tier' => 'gold']]);
        $this->assertSame(['tier' => 'gold'], $subscription->fresh()->metadata);

        $page->callAction('pause');
        $this->assertSame(SubscriptionStatus::Paused, $subscription->fresh()->status);
        $page->assertActionHidden('pause');
        $page->callAction('resume');
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);

        $page->callAction('createSchedule');
        $schedule = SubscriptionSchedule::query()->where('subscription_id', $subscription->id)->firstOrFail();
        $this->assertSame($schedule->id, $subscription->fresh()->schedule_id);

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id]);
        $this->assertFalse(app(SubscriptionOperator::class)->cancelAt($subscription, now()->addDays(60)));
        foreach (['addItem', 'applyDiscount', 'cancelAt', 'createSchedule'] as $action) {
            $page->assertActionHidden($action);
        }
    }

    public function test_viewer_cannot_create_or_run_the_new_actions(): void
    {
        $this->login(UserRole::Viewer);
        $subscription = $this->makeSubscription();

        Livewire::test(ListSubscriptions::class)->assertActionHidden('createSubscription');

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id]);
        foreach (['endTrial', 'cancelAt', 'addItem', 'applyDiscount', 'editMetadata', 'createSchedule'] as $action) {
            $page->assertActionHidden($action);
        }

        $this->expectException(HttpException::class);
        app(SubscriptionOperator::class)->create($subscription->customer, [['price' => $subscription->items->first()->price_id]], []);
    }
}
