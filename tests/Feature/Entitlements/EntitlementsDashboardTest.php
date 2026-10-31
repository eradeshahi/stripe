<?php

namespace Tests\Feature\Entitlements;

use App\Billing\Enums\UserRole;
use App\Billing\Services\FeatureService;
use App\Billing\Services\ProductFeatureService;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\EntitlementsRelationManager;
use App\Filament\Resources\Features\Pages\ManageFeatures;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\FeaturesRelationManager;
use App\Models\ActiveEntitlement;
use App\Models\Feature;
use App\Models\ProductFeature;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class EntitlementsDashboardTest extends TestCase
{
    private function loginAs(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    public function test_features_are_managed_attached_and_shown_on_the_customer(): void
    {
        $this->loginAs(UserRole::Admin);
        $this->get('/dashboard/features')->assertOk();

        Livewire::test(ManageFeatures::class)
            ->mountAction('create')
            ->fillForm(['name' => 'Single sign-on', 'lookup_key' => 'sso'])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $feature = Feature::query()->where('lookup_key', 'sso')->firstOrFail();

        Livewire::test(ManageFeatures::class)->callTableAction('edit', $feature, ['name' => 'SSO', 'metadata' => []]);
        $this->assertSame('SSO', $feature->fresh()->name);

        $price = $this->makePrice();
        $product = $price->product;
        Livewire::test(FeaturesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->callTableAction('attach', data: ['feature' => $feature->id]);
        $link = ProductFeature::query()->where('product_id', $product->id)->firstOrFail();

        $customer = $this->makeCustomer();
        $this->makeSubscription($customer, $price);
        $this->assertSame(1, ActiveEntitlement::query()->where('customer_id', $customer->id)->count());

        Livewire::test(EntitlementsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->assertCanSeeTableRecords(ActiveEntitlement::query()->get());

        ActiveEntitlement::query()->delete();
        Livewire::test(EntitlementsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->callTableAction('recompute');
        $this->assertSame(1, ActiveEntitlement::query()->where('customer_id', $customer->id)->count());

        Livewire::test(ManageFeatures::class)->callTableAction('archive', $feature);
        $this->assertFalse($feature->fresh()->active);
        $this->assertSame(0, ActiveEntitlement::query()->count());

        Livewire::test(FeaturesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->callTableAction('detach', $link);
        $this->assertSame(0, ProductFeature::query()->count());
    }

    public function test_viewers_cannot_change_features(): void
    {
        $this->loginAs(UserRole::Viewer);
        $feature = app(FeatureService::class)->create(['name' => 'SSO', 'lookup_key' => 'sso']);
        $product = $this->makeProduct();
        $link = app(ProductFeatureService::class)->attach($product, $feature->id);

        Livewire::test(ManageFeatures::class)->assertActionHidden('create')
            ->assertTableActionHidden('edit', $feature)->assertTableActionHidden('archive', $feature);
        Livewire::test(FeaturesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->assertTableActionHidden('attach')->assertTableActionHidden('detach', $link);
        Livewire::test(EntitlementsRelationManager::class, ['ownerRecord' => $this->makeCustomer(), 'pageClass' => ViewCustomer::class])
            ->assertTableActionHidden('recompute');
    }
}
