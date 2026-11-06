<?php

namespace Tests\Feature\PaymentLinks;

use App\Billing\Enums\UserRole;
use App\Billing\Services\PaymentLinkService;
use App\Billing\Services\PricingTableService;
use App\Filament\Resources\PaymentLinks\Pages\ManagePaymentLinks;
use App\Filament\Resources\PricingTables\Pages\CreatePricingTable;
use App\Filament\Resources\PricingTables\Pages\EditPricingTable;
use App\Filament\Resources\PricingTables\Pages\ListPricingTables;
use App\Filament\Resources\PricingTables\Pages\ViewPricingTable;
use App\Models\PaymentLink;
use App\Models\PricingTable;
use App\Models\User;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentLinksDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sessions and links that take a payment now need a gateway (docs/features/payment-gateways.md).
        config(['billing.payments.default' => 'fake']);
    }

    private function loginAs(UserRole $role): User
    {
        $user = User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_payment_links_are_created_listed_and_deactivated(): void
    {
        $this->loginAs(UserRole::Admin);
        $price = $this->makePrice();
        $this->get('/dashboard/payment-links')->assertOk();

        Livewire::test(ManagePaymentLinks::class)
            ->mountAction('create')
            ->fillForm([
                'line_items' => [['price' => $price->id, 'quantity' => 2, 'adjustable' => true, 'minimum' => 1, 'maximum' => 5]],
                'trial_period_days' => 14,
                'allow_promotion_codes' => true,
                'after_completion_type' => 'redirect',
                'redirect_url' => 'https://shop.example.com/thanks',
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $link = PaymentLink::query()->sole();
        $item = $link->items()->sole();
        $this->assertEquals([2, ['enabled' => true, 'minimum' => 1, 'maximum' => 5]], [$item->quantity, $item->adjustable_quantity]);
        $this->assertSame(14, $link->subscription_data['trial_period_days']);
        $this->assertTrue($link->allow_promotion_codes);
        $this->assertSame('https://shop.example.com/thanks', $link->after_completion['redirect']['url']);

        Livewire::test(ManagePaymentLinks::class)
            ->assertCanSeeTableRecords([$link])
            ->assertSee($link->url())
            ->callTableAction('deactivate', $link);
        $this->assertFalse($link->fresh()->active);

        Livewire::test(ManagePaymentLinks::class)
            ->assertCanNotSeeTableRecords([$link])
            ->filterTable('active', false)
            ->assertCanSeeTableRecords([$link])
            ->callTableAction('activate', $link);
        $this->assertTrue($link->fresh()->active);

        Livewire::test(ManagePaymentLinks::class)
            ->mountAction('create')
            ->fillForm(['line_items' => [['price' => $price->id, 'quantity' => 1]], 'after_completion_type' => 'redirect', 'redirect_url' => 'http://insecure.example.com'])
            ->callMountedAction()
            ->assertNotified('Action failed');
        $this->assertSame(1, PaymentLink::query()->count());
    }

    public function test_viewers_can_look_but_not_change(): void
    {
        $this->loginAs(UserRole::Viewer);
        $link = app(PaymentLinkService::class)->create(['line_items' => [['price' => $this->makePrice()->id]]]);

        Livewire::test(ManagePaymentLinks::class)->assertActionHidden('create')
            ->assertTableActionHidden('deactivate', $link);
        $this->get('/dashboard/pricing-tables')->assertOk();
        $this->get('/dashboard/pricing-tables/create')->assertForbidden();

        $table = app(PricingTableService::class)->create(['name' => 'T', 'columns' => [['product' => $link->items()->sole()->price->product_id, 'prices' => [$link->items()->sole()->price_id]]]]);
        Livewire::test(ViewPricingTable::class, ['record' => $table->id])->assertActionHidden('edit')->assertActionHidden('delete');
        $this->get("/dashboard/pricing-tables/{$table->id}/edit")->assertForbidden();
    }

    public function test_pricing_table_builder_preview_and_embed_code(): void
    {
        $this->loginAs(UserRole::Admin);
        $product = $this->makeProduct(['name' => 'Starter']);
        $monthly = $this->makePrice(['product' => $product]);
        $yearly = $this->makePrice(['product' => $product, 'recurring_interval' => 'year', 'unit_amount' => 10000]);
        $this->get('/dashboard/pricing-tables')->assertOk();
        $this->get('/dashboard/pricing-tables/create')->assertOk();

        Livewire::test(CreatePricingTable::class)
            ->fillForm([
                'name' => 'Website plans',
                'allowed_origins' => ['https://shop.example.com'],
                'columns' => [['product' => $product->id, 'highlighted' => true, 'prices' => [$monthly->id, $yearly->id], 'button_text' => 'Join', 'features' => "One seat\n\nEmail support"]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $table = PricingTable::query()->sole();
        $this->assertSame(['One seat', 'Email support'], $table->columns[0]['features']);
        $this->assertSame(2, PaymentLink::query()->count());

        $this->get("/dashboard/pricing-tables/{$table->id}")->assertOk()
            ->assertSee($table->url())->assertSee(e($table->embedCode()), false)->assertSee('<iframe', false);
        Livewire::test(ListPricingTables::class)->assertCanSeeTableRecords([$table]);

        Livewire::test(EditPricingTable::class, ['record' => $table->id])
            ->assertFormSet(function (array $state) use ($product, $monthly, $yearly) {
                $column = array_values($state['columns'])[0];
                $this->assertSame(['Website plans', $product->id, [$monthly->id, $yearly->id], "One seat\nEmail support"], [$state['name'], $column['product'], $column['prices'], $column['features']]);
            })
            ->fillForm(['name' => 'Renamed', 'columns' => [['product' => $product->id, 'prices' => [$monthly->id]]]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Renamed', $table->fresh()->name);
        $this->assertSame(1, PaymentLink::query()->where('active', true)->count());

        Livewire::test(CreatePricingTable::class)
            ->fillForm(['name' => 'Bad', 'allowed_origins' => ['https://a.com/x'], 'columns' => [['product' => $product->id, 'prices' => [$monthly->id]]]])
            ->call('create')
            ->assertNotified('Action failed');
        $this->assertSame(1, PricingTable::query()->count());

        Livewire::test(ViewPricingTable::class, ['record' => $table->id])->callAction('delete');
        $this->assertSame(0, PricingTable::query()->count());
        $this->assertSame(0, PaymentLink::query()->where('active', true)->count());
    }
}
