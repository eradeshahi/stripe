<?php

namespace Tests\Feature\Credits;

use App\Billing\Enums\UserRole;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\CreditGrantsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Models\CreditGrant;
use App\Models\Customer;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class CreditsDashboardTest extends TestCase
{
    use MeteredSetup;

    private function login(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    private function grants(Customer $customer)
    {
        return Livewire::test(CreditGrantsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class]);
    }

    public function test_admin_grants_expires_and_voids_credit_on_the_customer_page(): void
    {
        $this->login(UserRole::Admin);
        $customer = $this->makeCustomer();

        $page = $this->grants($customer);
        $page->callTableAction('grant', data: [
            'name' => 'Goodwill', 'currency' => 'usd', 'amount' => '12.50', 'category' => 'promotional', 'scope' => 'all', 'priority' => 20,
        ])->assertHasNoTableActionErrors();

        $grant = CreditGrant::query()->sole();
        $this->assertSame([1250, 'all', 20, 'Goodwill'], [$grant->amount, $grant->scope, $grant->priority, $grant->name]);
        $page->assertSee('Credit balance: 12.50 USD available')->assertCanSeeTableRecords([$grant]);

        $page->callTableAction('expire', $grant);
        $this->assertTrue($grant->fresh()->isExpired());
        $page->assertTableActionHidden('expire', $grant)->assertSee('Credit balance: none');

        $other = CreditGrant::findOrFail($this->grant($customer, 400)['id']);
        $page->callTableAction('void', $other);
        $this->assertTrue($other->fresh()->isVoided());

        $page->callTableAction('grant', data: ['currency' => 'usd', 'amount' => '0', 'category' => 'paid', 'scope' => 'metered', 'priority' => 50]);
        $this->assertSame(2, CreditGrant::query()->count());
    }

    public function test_viewer_cannot_grant_or_void(): void
    {
        $customer = $this->makeCustomer();
        $grant = CreditGrant::findOrFail($this->grant($customer, 400)['id']);
        $this->login(UserRole::Viewer);

        $this->grants($customer)->assertTableActionHidden('grant')->assertTableActionHidden('void', $grant)->assertTableActionHidden('expire', $grant);
    }

    public function test_billing_threshold_is_set_on_create_and_edited_on_the_subscription_page(): void
    {
        $this->login(UserRole::Admin);
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['usage_type' => 'metered', 'meter_id' => $this->meter()->id, 'unit_amount' => 10]);

        Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->callTableAction('createSubscription', data: [
                'items' => [['price' => $price->id]], 'collection_method' => 'send_invoice', 'days_until_due' => 7, 'trial' => 'none',
                'billing_threshold_amount' => '50.00', 'billing_threshold_reset' => true,
            ]);

        $subscription = $customer->subscriptions()->sole();
        $this->assertSame(['amount_gte' => 5000, 'reset_billing_cycle_anchor' => true], $subscription->billing_thresholds);

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id]);
        $page->callAction('billingThreshold', ['billing_threshold_amount' => '20', 'billing_threshold_reset' => false])->assertHasNoActionErrors();
        $this->assertSame(['amount_gte' => 2000, 'reset_billing_cycle_anchor' => false], $subscription->fresh()->billing_thresholds);

        $page->callAction('billingThreshold', ['billing_threshold_amount' => null]);
        $this->assertNull($subscription->fresh()->billing_thresholds);
    }
}
