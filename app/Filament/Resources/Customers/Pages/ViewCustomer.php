<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Billing\Services\AuditLogger;
use App\Billing\Services\CustomerBalanceService;
use App\Billing\Services\CustomerService;
use App\Billing\Services\DiscountService;
use App\Filament\Resources\Customers\CustomerForm;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\Currencies;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\ServiceCall;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\PromotionCode;
use App\Security\PasswordConfirmation;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->record->name ?? $this->record->email ?? $this->record->id;
    }

    protected function getHeaderActions(): array
    {
        $write = fn () => Gate::allows('billing.write');

        return [
            Action::make('edit')->icon('heroicon-o-pencil-square')->visible($write)
                ->modalHeading(__('Edit customer'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(CustomerForm::schema())])
                ->fillForm(fn (Customer $record) => CustomerForm::fill($record))
                ->action(function (array $data, Customer $record, Action $action): void {
                    ServiceCall::run($action, fn () => app(CustomerService::class)->update($record, CustomerForm::payload($data, $record)), 'Customer updated');
                    $this->record->refresh();
                }),

            Action::make('adjustBalance')->label('Adjust balance')->icon('heroicon-o-banknotes')->color('gray')->visible($write)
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
                }),

            Action::make('applyCoupon')->label('Apply coupon')->icon('heroicon-o-ticket')->color('gray')->visible($write)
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
                }),

            Action::make('removeDiscount')->label('Remove discount')->icon('heroicon-o-x-circle')->color('gray')
                ->requiresConfirmation()
                ->visible(fn () => Gate::allows('billing.write') && CustomerResource::activeDiscount($this->record) !== null)
                ->action(function (Customer $record, Action $action): void {
                    $discount = ServiceCall::run($action, fn () => app(DiscountService::class)->removeCustomerDiscount($record), 'Discount removed');

                    app(AuditLogger::class)->record('customer.discount_removed', $record, ['discount' => $discount->id]);
                }),

            SensitiveAction::protect(Action::make('delete'))->icon('heroicon-o-trash')->color('danger')->visible($write)
                ->requiresConfirmation()
                ->modalDescription(__('Deleting a customer cancels all of their active subscriptions immediately.'))
                ->action(function (Customer $record, Action $action): void {
                    app(PasswordConfirmation::class)->ensureRecent();
                    ServiceCall::run($action, fn () => app(CustomerService::class)->delete($record), 'Customer deleted');

                    $this->redirect(CustomerResource::getUrl());
                }),
        ];
    }

    /** @return array<string, string> */
    private function redeemableCoupons(): array
    {
        return Coupon::query()->latest()->get()->filter->isRedeemable()
            ->mapWithKeys(fn (Coupon $c) => [$c->public_id => trim(($c->name ?? '').' ('.$c->public_id.')')])->all();
    }
}
