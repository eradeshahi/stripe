<?php

namespace Tests\Feature\Quotes;

use App\Billing\Enums\UserRole;
use App\Billing\Services\TestClockService;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Models\Quote;
use App\Models\TaxRegistration;
use App\Models\TaxRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\TestCase;

class QuoteDashboardTest extends TestCase
{
    private function actAs(UserRole $role): void
    {
        $this->actingAs(User::create([
            'name' => 'Tester', 'email' => $role->value.'@example.com', 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]));
    }

    public function test_admin_creates_edits_finalizes_shares_and_accepts_a_quote(): void
    {
        $customer = $this->makeCustomer();
        $price = $this->makePrice(['unit_amount' => 1500]);
        $this->actAs(UserRole::Admin);

        $this->get('/dashboard/quotes')->assertOk();

        Livewire::test(ListQuotes::class)
            ->mountAction('createQuote')
            ->assertActionDataSet(function (array $data): void {
                $this->assertCount(1, $data['items']);
                $this->assertGreaterThan(0, $data['days_until_due']);
            })
            ->unmountAction()
            ->callAction('createQuote', [
                'customer' => $customer->id, 'items' => [['price' => $price->id, 'quantity' => 2]], 'collection_method' => 'charge_automatically',
                'expires_at' => now()->addDays(10)->toDateTimeString(), 'header' => 'Offer',
            ])
            ->assertHasNoActionErrors();

        $quote = Quote::query()->firstOrFail();
        $this->assertSame(['draft', 3000, 'Offer'], [$quote->status, $quote->amount_total, $quote->header]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'quote.created', 'object_id' => $quote->id]);

        $view = Livewire::test(ViewQuote::class, ['record' => $quote->id]);
        $view->callAction('edit', [
            'customer' => $customer->id, 'items' => [['price' => $price->id, 'quantity' => 3]], 'collection_method' => 'charge_automatically',
            'expires_at' => now()->addDays(10)->toDateTimeString(), 'header' => '',
        ])->assertHasNoActionErrors();
        $this->assertSame([4500, null], [$quote->fresh()->amount_total, $quote->fresh()->header]);

        $view->assertActionHidden('link')->callAction('finalize');
        $quote = $quote->fresh();
        $this->assertSame(['open', 'QT-INV-0001-1'], [$quote->status, $quote->number]);

        $this->get("/dashboard/quotes/{$quote->id}")->assertOk()->assertSee('QT-INV-0001-1');
        Livewire::test(ViewQuote::class, ['record' => $quote->id])
            ->assertActionVisible('link')->assertActionVisible('pdf')->assertActionHidden('edit')
            ->callAction('link')->assertSee($quote->hostedUrl());

        Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction('revise')->assertHasNoActionErrors();
        $revision = Quote::query()->where('root_quote_id', $quote->id)->firstOrFail();
        $this->assertSame(['draft', 4500], [$revision->status, $revision->amount_total]);

        Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction('accept');

        $quote = $quote->fresh();
        $this->assertSame('accepted', $quote->status);
        $this->assertSame('canceled', $revision->fresh()->status);
        $this->assertNotNull($quote->subscription_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'quote.accepted', 'object_id' => $quote->id]);
    }

    public function test_dashboard_actions_run_at_the_customer_test_clock_and_edits_keep_subscription_data(): void
    {
        $clock = app(TestClockService::class)->create(CarbonImmutable::now()->subDays(20), 'Quotes');
        $customer = $this->makeCustomer(['test_clock_id' => $clock->id]);
        $price = $this->makePrice(['unit_amount' => 1000]);
        $quote = $this->postJson('/v1/quotes', [
            'customer' => $customer->id, 'line_items' => [['price' => $price->id]], 'expires_at' => $clock->frozen_time->addDays(5)->getTimestamp(),
            'subscription_data' => ['description' => 'Kept', 'metadata' => ['po' => '9']],
        ], $this->apiHeaders())->assertOk()->json();
        $this->actAs(UserRole::Admin);

        // Past on the wall clock, still valid on the test clock.
        Livewire::test(ViewQuote::class, ['record' => $quote['id']])->callAction('edit', [
            'customer' => $customer->id, 'items' => [['price' => $price->id, 'quantity' => 2]], 'collection_method' => 'charge_automatically',
            'trial_period_days' => 7, 'expires_at' => $clock->frozen_time->addDays(5)->toDateTimeString(),
        ])->assertHasNoActionErrors();
        $this->assertEqualsCanonicalizing(['description' => 'Kept', 'trial_period_days' => 7, 'metadata' => ['po' => '9']], Quote::query()->findOrFail($quote['id'])->subscription_data);

        Livewire::test(ViewQuote::class, ['record' => $quote['id']])->callAction('finalize');
        Livewire::test(ViewQuote::class, ['record' => $quote['id']])->callAction('accept');

        $accepted = Quote::query()->findOrFail($quote['id']);
        $this->assertSame('accepted', $accepted->status);
        $this->assertSame($clock->frozen_time->getTimestamp(), $accepted->accepted_at->getTimestamp());
    }

    public function test_form_sets_and_clears_automatic_tax(): void
    {
        $customer = $this->makeCustomer(['address' => ['country' => 'IR', 'city' => 'Tehran', 'line1' => 'Valiasr 1']]);
        $price = $this->makePrice(['unit_amount' => 1000]);
        TaxRegistration::create(['country' => 'IR', 'active_from' => now()->subDay()]);
        TaxRule::create(['country' => 'IR', 'percentage' => '10', 'display_name' => 'VAT', 'tax_type' => 'vat', 'active' => true]);
        $this->actAs(UserRole::Admin);
        $form = [
            'customer' => $customer->id, 'items' => [['price' => $price->id, 'quantity' => 2]], 'collection_method' => 'charge_automatically',
            'expires_at' => now()->addDays(10)->toDateTimeString(),
        ];

        Livewire::test(ListQuotes::class)->callAction('createQuote', $form + ['automatic_tax' => true])->assertHasNoActionErrors();
        $quote = Quote::query()->firstOrFail();
        $this->assertTrue($quote->automatic_tax_enabled);

        // 2 x 1000 = 2000 + 10% = 200 once finalized.
        Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction('finalize');
        $quote = $quote->fresh();
        $this->assertSame([200, 2200], [$quote->amount_tax, $quote->amount_total]);

        $draft = Quote::create(['customer_id' => $customer->id, 'currency' => 'usd', 'collection_method' => 'charge_automatically', 'expires_at' => now()->addDays(5), 'automatic_tax_enabled' => true]);
        Livewire::test(ViewQuote::class, ['record' => $draft->id])->callAction('edit', $form + ['automatic_tax' => false])->assertHasNoActionErrors();
        $this->assertFalse((bool) $draft->fresh()->automatic_tax_enabled);
    }

    public function test_cancel_and_read_only_roles(): void
    {
        $customer = $this->makeCustomer();
        $quote = Quote::create([
            'customer_id' => $customer->id, 'currency' => 'usd', 'collection_method' => 'charge_automatically', 'expires_at' => now()->addDays(5),
        ]);

        $this->actAs(UserRole::Viewer);
        Livewire::test(ListQuotes::class)->assertCanSeeTableRecords([$quote])->assertActionHidden('createQuote');
        Livewire::test(ViewQuote::class, ['record' => $quote->id])->assertActionHidden('finalize')->assertActionHidden('cancel');

        $this->actAs(UserRole::Admin);
        Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction('cancel');
        $this->assertSame('canceled', $quote->fresh()->status);
    }
}
