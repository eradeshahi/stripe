<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Services\AuditLogger;
use App\Billing\Services\CustomerBalanceService;
use App\Billing\Services\CustomerService;
use App\Billing\Services\DiscountService;
use App\Filament\Resources\Customers\CustomerForm;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\RelationManagers\BalanceTransactionsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\CreditGrantsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\CreditNotesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\EntitlementsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Customers\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\Customers\RelationManagers\QuotesRelationManager;
use App\Filament\Resources\Invoices\InvoiceDraftActions;
use App\Filament\Resources\Quotes\QuoteActions;
use App\Filament\Resources\Subscriptions\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionOperator;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Support\Currencies;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\ServiceCall;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\PromotionCode;
use App\Models\Subscription;
use App\Security\PasswordConfirmation;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/** Stripe-style customer page: sections stacked on the left, the details panel on the right. */
class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    /** Sections below the fold load when scrolled into view. */
    private const LAZY = [
        QuotesRelationManager::class, CreditNotesRelationManager::class, BalanceTransactionsRelationManager::class,
        CreditGrantsRelationManager::class, EntitlementsRelationManager::class, EventsRelationManager::class,
    ];

    /** @var array<string, mixed> */
    private array $memo = [];

    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->load(['taxIds', 'testClock']);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->record->name ?? $this->record->email ?? $this->record->id;
    }

    public function getHeading(): string|Htmlable
    {
        return new HtmlString(view('filament.customers.heading', ['customer' => $this->getRecord(), 'title' => $this->getTitle()])->render());
    }

    public function getSubheading(): ?string
    {
        return $this->record->name ? $this->record->email : null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])->schema([
                Group::make(fn () => $this->sections())->columnSpan(['lg' => 2]),
                Group::make([$this->getInfolistContentComponent()])->columnSpan(['lg' => 1]),
            ]),
        ]);
    }

    /** @return list<Component> */
    private function sections(): array
    {
        $sections = [];

        foreach ($this->getCachedRelationManagers() as $manager) {
            $class = $this->normalizeRelationManagerClass($manager);

            if ($class === InvoicesRelationManager::class) {
                $sections[] = $this->upcomingInvoiceSection();
            }

            $sections[] = Livewire::make($class, [...$this->getRelationManagerLivewireData(), 'lazy' => in_array($class, self::LAZY, true)])->key($class);
        }

        return $sections;
    }

    private function upcomingInvoiceSection(): Component
    {
        return Section::make(__('Upcoming invoice'))->compact()
            ->visible(fn () => $this->upcomingSubscription() !== null)
            ->description(fn () => __('Next invoice of subscription :id', ['id' => $this->upcomingSubscription()?->id]))
            ->headerActions([
                Action::make('openUpcomingSubscription')->label('View subscription')->link()
                    ->url(fn () => SubscriptionResource::getUrl('view', ['record' => $this->upcomingSubscription()])),
            ])
            ->schema([
                View::make('filament.subscriptions.upcoming-invoice')
                    ->viewData(fn () => ['preview' => $this->memo['preview'] ??= app(SubscriptionOperator::class)->upcoming($this->upcomingSubscription())]),
            ]);
    }

    /** The renewing subscription that bills next: the platform previews invoices per subscription. */
    private function upcomingSubscription(): ?Subscription
    {
        if (! array_key_exists('subscription', $this->memo)) {
            $this->memo['subscription'] = Subscription::query()->where('customer_id', $this->getRecord()->getKey())
                ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue])
                ->where('cancel_at_period_end', false)
                ->orderBy('current_period_end')->first();
        }

        return $this->memo['subscription'];
    }

    protected function getHeaderActions(): array
    {
        $write = fn () => Gate::allows('billing.write');
        $customer = $this->getRecord();

        return [
            InvoiceDraftActions::create($customer->getKey())->label('Create invoice')->color('gray'),
            SubscriptionForm::action($customer),

            Action::make('edit')->icon('heroicon-o-pencil-square')->color('gray')->visible($write)
                ->modalHeading(__('Edit customer'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(CustomerForm::schema())])
                ->fillForm(fn (Customer $record) => CustomerForm::fill($record))
                ->action(function (array $data, Customer $record, Action $action): void {
                    ServiceCall::run($action, fn () => app(CustomerService::class)->update($record, CustomerForm::payload($data, $record)), 'Customer updated');
                    $this->record->refresh();
                }),

            ActionGroup::make([
                $this->adjustBalanceAction(),
                $this->applyCouponAction(),

                Action::make('removeDiscount')->label('Remove discount')->icon('heroicon-o-x-circle')
                    ->requiresConfirmation()
                    ->visible(fn () => Gate::allows('billing.write') && CustomerResource::activeDiscount($this->record) !== null)
                    ->action(function (Customer $record, Action $action): void {
                        $discount = ServiceCall::run($action, fn () => app(DiscountService::class)->removeCustomerDiscount($record), 'Discount removed');

                        app(AuditLogger::class)->record('customer.discount_removed', $record, ['discount' => $discount->id]);
                    }),

                QuoteActions::create()->icon('heroicon-o-document-text')
                    ->fillForm(fn () => ['customer' => $customer->getKey(), 'collection_method' => 'charge_automatically', 'expires_at' => now()->addDays(30)]),

                SensitiveAction::protect(Action::make('delete'))->label('Delete customer')->icon('heroicon-o-trash')->color('danger')->visible($write)
                    ->requiresConfirmation()
                    ->modalDescription(__('Deleting a customer cancels all of their active subscriptions immediately.'))
                    ->action(function (Customer $record, Action $action): void {
                        app(PasswordConfirmation::class)->ensureRecent();
                        ServiceCall::run($action, fn () => app(CustomerService::class)->delete($record), 'Customer deleted');

                        $this->redirect(CustomerResource::getUrl());
                    }),
            ])->label(__('More'))->icon(Heroicon::EllipsisHorizontal)->color('gray')->button(),
        ];
    }

    private function adjustBalanceAction(): Action
    {
        return Action::make('adjustBalance')->label('Adjust balance')->icon('heroicon-o-banknotes')->visible(fn () => Gate::allows('billing.write'))
            ->modalHeading(__('Adjust customer balance'))
            ->schema([
                Radio::make('direction')->options(['credit' => __('Credit the customer (reduces next invoice)'), 'debit' => __('Debit the customer (added to next invoice)')])
                    ->default('credit')->required(),
                Select::make('currency')->options(Currencies::options())->default(Currencies::default())->required()->searchable()
                    ->visible(fn () => $this->record->currency === null),
                TextInput::make('amount')->numeric()->minValue(0.01)->required()
                    ->helperText(fn () => __('In :currency major units, e.g. 10.50', ['currency' => strtoupper($this->record->currency ?? Currencies::default())])),
                TextInput::make('description')->maxLength(350),
            ])
            ->action(function (array $data, Customer $record, Action $action): void {
                $currency = $record->currency ?? $data['currency'];
                $minor = Currencies::toMinor($data['amount'], $currency);

                if ($minor === null || $minor <= 0) {
                    ServiceCall::fail($action, 'Enter an amount greater than zero.');

                    return;
                }

                $amount = $data['direction'] === 'credit' ? -$minor : $minor;

                $transaction = ServiceCall::run($action, fn () => app(CustomerBalanceService::class)->apply(
                    $record, $amount, CustomerBalanceService::ADJUSTMENT, $currency, ['description' => $data['description'] ?? null],
                ), 'Balance adjusted');

                app(AuditLogger::class)->record('customer.balance_adjusted', $record, null, [
                    'transaction' => $transaction->id, 'amount' => $amount, 'currency' => $currency, 'ending_balance' => $transaction->ending_balance,
                ]);

                $this->redirect(CustomerResource::getUrl('view', ['record' => $record]));
            });
    }

    private function applyCouponAction(): Action
    {
        return Action::make('applyCoupon')->label('Apply coupon')->icon('heroicon-o-ticket')->visible(fn () => Gate::allows('billing.write'))
            ->modalHeading(__('Apply a coupon to this customer'))
            ->modalDescription(__('Replaces the customer-level discount, if there is one. Pick a coupon or enter a promotion code.'))
            ->schema([
                Select::make('coupon')->options(fn () => $this->redeemableCoupons())->searchable()
                    ->placeholder(__('Choose a coupon')),
                TextInput::make('promotion_code')->label('Or promotion code')->maxLength(500),
            ])
            ->action(function (array $data, Customer $record, Action $action): void {
                $code = trim((string) ($data['promotion_code'] ?? ''));
                $promotion = null;

                if ($code !== '') {
                    $promotion = PromotionCode::query()->where('code_normalized', strtolower($code))->get()
                        ->first(fn (PromotionCode $p) => $p->isActive() && ($p->customer_id === null || $p->customer_id === $record->id));

                    if (! $promotion) {
                        ServiceCall::fail($action, __("No active promotion code ':code' is available for this customer.", ['code' => $code]));

                        return;
                    }
                }

                $discount = ServiceCall::run($action, function () use ($data, $promotion, $record) {
                    $discounts = app(DiscountService::class);

                    return $discounts->redeem($discounts->resolve($promotion ? null : ($data['coupon'] ?? null), $promotion?->id), $record);
                }, 'Coupon applied');

                app(AuditLogger::class)->record('customer.coupon_applied', $record, null, ['discount' => $discount->id, 'coupon' => $discount->coupon->public_id]);
            });
    }

    /** @return array<string, string> */
    private function redeemableCoupons(): array
    {
        return Coupon::query()->latest()->get()->filter->isRedeemable()
            ->mapWithKeys(fn (Coupon $c) => [$c->public_id => trim(($c->name ?? '').' ('.$c->public_id.')')])->all();
    }
}
