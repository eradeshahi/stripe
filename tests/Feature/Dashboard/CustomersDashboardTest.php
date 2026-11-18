<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Services\CouponService;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CustomersDashboardTest extends TestCase
{
    private function loginAs(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_admin_manages_customers_through_the_services(): void
    {
        $this->loginAs(UserRole::Admin);
        $jenny = $this->makeCustomer(['name' => 'Jenny Rosen', 'email' => 'jenny@example.com', 'metadata' => ['plan' => 'gold']]);
        $other = $this->makeCustomer(['name' => 'Bob', 'email' => 'bob@example.com']);
        $coupon = app(CouponService::class)->create(['id' => 'SAVE20', 'percent_off' => 20]);
        $foreign = $this->inMode(false, fn () => $this->makeCustomer(['name' => 'Rival customer']), $this->createAccount('Rival'));

        $this->get('/dashboard/customers')->assertOk()->assertSee('Jenny Rosen');
        $this->get('/dashboard/customers/'.$jenny->id)->assertOk()->assertSee('Subscriptions')->assertSee('Payment methods');

        Livewire::test(ListCustomers::class)
            ->assertCanSeeTableRecords([$jenny, $other])
            ->assertCanNotSeeTableRecords([$foreign])
            ->searchTable("email:'bob@example.com'")
            ->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$jenny])
            ->mountAction('create')
            ->fillForm(['name' => 'Alice', 'email' => 'alice@example.com', 'currency' => 'usd', 'tax_exempt' => 'none', 'metadata' => [['key' => 'tier', 'value' => 'a']]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('a', Customer::query()->where('email', 'alice@example.com')->firstOrFail()->metadata['tier']);
        $this->assertDatabaseHas('events', ['type' => 'customer.created']);

        $jenny->update(['address' => ['country' => 'us']]);
        $page = Livewire::test(ViewCustomer::class, ['record' => $jenny->id])->assertOk();

        $page->mountAction('edit')
            ->fillForm(['name' => 'Jenny R.', 'metadata' => []])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $jenny->refresh();
        $this->assertSame(['Jenny R.', 'US'], [$jenny->name, $jenny->address['country']]);
        $this->assertSame([], $jenny->metadata);

        $page->mountAction('adjustBalance')
            ->fillForm(['direction' => 'credit', 'currency' => 'usd', 'amount' => '12.50', 'description' => 'Goodwill'])
            ->callMountedAction();
        $jenny->refresh();
        $this->assertSame(-1250, $jenny->balance);
        $this->assertDatabaseHas('customer_balance_transactions', ['customer_id' => $jenny->id, 'amount' => -1250, 'type' => 'adjustment']);

        $page->mountAction('applyCoupon')->fillForm(['coupon' => 'SAVE20'])->callMountedAction();
        $this->assertDatabaseHas('discounts', ['customer_id' => $jenny->id]);
        $this->assertSame(1, $coupon->fresh()->times_redeemed);
        $page->assertActionVisible('removeDiscount')->callAction('removeDiscount');
        $this->assertSoftDeleted('discounts', ['customer_id' => $jenny->id]);

        $this->assertEqualsCanonicalizing(
            ['customer.balance_adjusted', 'customer.coupon_applied', 'customer.discount_removed'],
            AuditLog::query()->whereIn('action', ['customer.balance_adjusted', 'customer.coupon_applied', 'customer.discount_removed'])->pluck('action')->all(),
        );
    }

    public function test_refusals_surface_as_notifications_and_viewers_cannot_mutate(): void
    {
        $this->loginAs(UserRole::Admin);
        $customer = $this->makeCustomer(['currency' => 'usd']);
        app(CouponService::class)->create(['id' => 'EURONLY', 'amount_off' => 500, 'currency' => 'eur']);

        Livewire::test(ViewCustomer::class, ['record' => $customer->id])
            ->mountAction('applyCoupon')->fillForm(['coupon' => 'EURONLY'])->callMountedAction()
            ->assertNotified('Action failed');
        Livewire::test(ViewCustomer::class, ['record' => $customer->id])
            ->mountAction('applyCoupon')->fillForm(['promotion_code' => 'NOPE'])->callMountedAction()
            ->assertNotified('Action failed');
        $this->assertDatabaseCount('discounts', 0);

        $this->flushSession();
        $this->loginAs(UserRole::Viewer);

        Livewire::test(ListCustomers::class)->assertActionHidden('create');
        $page = Livewire::test(ViewCustomer::class, ['record' => $customer->id])->assertOk();
        foreach (['edit', 'adjustBalance', 'applyCoupon', 'delete'] as $action) {
            $page->assertActionHidden($action);
        }
    }
}
