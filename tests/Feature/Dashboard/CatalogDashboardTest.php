<?php

namespace Tests\Feature\Dashboard;

use App\Billing\Enums\UserRole;
use App\Billing\Services\CouponService;
use App\Billing\Services\PromotionCodeService;
use App\Billing\Services\TaxRateService;
use App\Filament\Resources\Coupons\Pages\ManageCoupons;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\PricesRelationManager;
use App\Filament\Resources\PromotionCodes\Pages\ManagePromotionCodes;
use App\Filament\Resources\TaxRates\Pages\ManageTaxRates;
use App\Models\Coupon;
use App\Models\Price;
use App\Models\Product;
use App\Models\PromotionCode;
use App\Models\TaxRate;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogDashboardTest extends TestCase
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

    public function test_products_and_prices_including_tiers(): void
    {
        $this->loginAs(UserRole::Admin);

        $this->get('/dashboard/products')->assertOk();
        $this->get('/dashboard/products/create')->assertOk();

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Platform',
                'unit_label' => 'seat',
                'prices' => [
                    ['currency' => 'usd', 'type' => 'recurring', 'interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed',
                        'billing_scheme' => 'per_unit', 'unit_amount' => '9.99', 'nickname' => 'Monthly', 'tax_behavior' => 'unspecified'],
                    ['currency' => 'usd', 'type' => 'recurring', 'interval' => 'year', 'interval_count' => 1, 'usage_type' => 'licensed',
                        'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'nickname' => 'Yearly tiered', 'tax_behavior' => 'unspecified',
                        'tiers' => [
                            ['up_to' => 10, 'unit_amount' => '5', 'flat_amount' => '1.50'],
                            ['up_to' => null, 'unit_amount' => '3', 'flat_amount' => null],
                        ]],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('name', 'Platform')->firstOrFail();
        $monthly = Price::query()->where('nickname', 'Monthly')->firstOrFail();
        $tiered = Price::query()->where('nickname', 'Yearly tiered')->firstOrFail();

        $this->assertSame($monthly->id, $product->default_price_id);
        $this->assertSame(999, $monthly->unit_amount);
        $this->assertSame('graduated', $tiered->tiers_mode);
        $this->assertSame([10, 'inf'], array_column($tiered->tiers, 'up_to'));
        $this->assertSame([500, 300], array_column($tiered->tiers, 'unit_amount'));
        $this->assertSame(150, $tiered->tiers[0]['flat_amount']);
        $this->assertDatabaseHas('events', ['type' => 'price.created']);

        $prices = Livewire::test(PricesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->assertCanSeeTableRecords([$monthly, $tiered])
            ->callTableAction('archive', $monthly)
            ->assertNotified('Action failed');
        $this->assertTrue($monthly->fresh()->active);

        $prices = Livewire::test(PricesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->callTableAction('makeDefault', $tiered)->callTableAction('archive', $monthly);
        $this->assertFalse($monthly->fresh()->active);

        $prices->mountAction(TestAction::make('addPrice')->table())
            ->fillForm(['currency' => 'eur', 'type' => 'one_time', 'billing_scheme' => 'per_unit', 'unit_amount' => '20', 'tax_behavior' => 'unspecified'])
            ->callMountedAction();
        $this->assertSame(2000, Price::query()->where('currency', 'eur')->firstOrFail()->unit_amount);

        Livewire::test(ViewProduct::class, ['record' => $product->id])->callAction('archive');
        $this->assertFalse($product->fresh()->active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.archived', 'object_id' => $product->id]);
        $this->get('/dashboard/products/'.$product->id)->assertOk()->assertSee('Platform');
    }

    public function test_viewer_cannot_change_the_catalog(): void
    {
        $product = $this->makeProduct();
        $price = $this->makePrice(['product' => $product]);
        $this->loginAs(UserRole::Viewer);

        $this->get('/dashboard/products')->assertOk()->assertSee($product->name);
        $this->get('/dashboard/products/create')->assertForbidden();
        Livewire::test(ListProducts::class)->assertActionHidden('create');

        $view = Livewire::test(ViewProduct::class, ['record' => $product->id]);
        foreach (['edit', 'archive', 'delete'] as $action) {
            $view->assertActionHidden($action);
        }

        Livewire::test(PricesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => ViewProduct::class])
            ->assertTableActionHidden('archive', $price)
            ->assertTableActionHidden('edit', $price);
    }

    public function test_coupons_and_promotion_codes(): void
    {
        $this->loginAs(UserRole::Admin);
        $this->get('/dashboard/coupons')->assertOk();
        $this->get('/dashboard/promotion-codes')->assertOk();

        Livewire::test(ManageCoupons::class)
            ->mountAction('create')
            ->fillForm(['id' => 'SPRING', 'name' => 'Spring sale', 'kind' => 'amount', 'amount_off' => '5.00', 'currency' => 'usd', 'duration' => 'repeating', 'duration_in_months' => 3, 'max_redemptions' => 2])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $coupon = Coupon::findPublic('SPRING');
        $this->assertSame(500, $coupon->amount_off);
        $this->assertSame(3, $coupon->duration_in_months);

        Livewire::test(ManageCoupons::class)
            ->mountAction('create')
            ->fillForm(['id' => 'SPRING', 'kind' => 'percent', 'percent_off' => 10, 'duration' => 'once'])
            ->callMountedAction()
            ->assertNotified('Action failed');
        $this->assertSame(1, Coupon::query()->count());

        Livewire::test(ManageCoupons::class)
            ->mountTableAction('createPromotionCode', $coupon)
            ->fillForm(['code' => 'SPRING5', 'first_time_transaction' => true, 'minimum_amount' => '20', 'minimum_amount_currency' => 'usd'])
            ->callMountedTableAction();

        $code = PromotionCode::query()->where('code', 'SPRING5')->firstOrFail();
        $this->assertTrue($code->first_time_transaction);
        $this->assertSame(2000, $code->minimum_amount);

        Livewire::test(ManagePromotionCodes::class)
            ->assertCanSeeTableRecords([$code])
            ->callTableAction('deactivate', $code);
        $this->assertFalse($code->fresh()->active_flag);

        Livewire::test(ManageCoupons::class)->callTableAction('delete', $coupon);
        $this->assertSoftDeleted('coupons', ['id' => $coupon->id]);

        $this->flushSession();
        $this->loginAs(UserRole::Viewer);
        $other = app(CouponService::class)->create(['percent_off' => 15]);
        $promo = app(PromotionCodeService::class)->create(['coupon' => $other->public_id, 'code' => 'FIFTEEN']);

        Livewire::test(ManageCoupons::class)->assertActionHidden('create')
            ->assertTableActionHidden('edit', $other)->assertTableActionHidden('delete', $other);
        Livewire::test(ManagePromotionCodes::class)->assertActionHidden('create')
            ->assertTableActionHidden('deactivate', $promo);
    }

    public function test_tax_rates(): void
    {
        $this->loginAs(UserRole::Admin);
        $this->get('/dashboard/tax-rates')->assertOk();

        Livewire::test(ManageTaxRates::class)
            ->mountAction('create')
            ->fillForm(['display_name' => 'VAT', 'percentage' => '19.5', 'inclusive' => true, 'country' => 'DE', 'tax_type' => 'vat'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $rate = TaxRate::query()->where('display_name', 'VAT')->firstOrFail();
        $this->assertTrue($rate->inclusive);
        $this->assertSame('DE', $rate->country);

        $page = Livewire::test(ManageTaxRates::class)
            ->callTableAction('edit', $rate, ['display_name' => 'German VAT', 'jurisdiction' => 'DE', 'metadata' => []]);
        $this->assertSame('German VAT', $rate->fresh()->display_name);

        $page->callTableAction('archive', $rate);
        $this->assertFalse($rate->fresh()->active);

        $this->flushSession();
        $this->loginAs(UserRole::Viewer);
        $active = app(TaxRateService::class)->create(['display_name' => 'Sales', 'percentage' => 5, 'inclusive' => false]);

        Livewire::test(ManageTaxRates::class)->assertActionHidden('create')
            ->assertTableActionHidden('edit', $active)->assertTableActionHidden('archive', $active);
    }
}
