<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Services\PaymentMethodService;
use App\Filament\Support\ServiceCall;
use App\Models\PaymentMethod;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class PaymentMethodsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentMethods';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Payment methods');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $write = fn () => Gate::allows('billing.write');
        $isDefault = fn (PaymentMethod $m) => $m->id === $this->getOwnerRecord()->invoiceSettings()['default_payment_method'];

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('label')->label('Method')->state(fn (PaymentMethod $m) => $m->label()),
                TextColumn::make('default')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (PaymentMethod $m) => $isDefault($m) ? 'Default' : null)->color('success'),
                TextColumn::make('expires')->state(fn (PaymentMethod $m) => $m->card ? sprintf('%02d/%d', $m->card['exp_month'], $m->card['exp_year']) : null)->placeholder('-'),
                TextColumn::make('billing_details.name')->label('Name')->placeholder('-'),
                TextColumn::make('provider'),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('setDefault')->label('Set default')->icon(Heroicon::OutlinedCheckCircle)
                    ->visible(fn (PaymentMethod $m) => $write() && ! $isDefault($m))
                    ->action(function (PaymentMethod $record, Action $action): void {
                        abort_unless(Gate::allows('billing.write'), 403);

                        ServiceCall::run($action, fn () => app(PaymentMethodService::class)->setDefault($this->getOwnerRecord(), $record, propagate: true), 'Default payment method updated');
                    }),
                Action::make('detach')->icon(Heroicon::OutlinedXCircle)->color('danger')->requiresConfirmation()
                    ->modalDescription(__('Detaching is final: the payment method cannot be attached again, and renewals stop using it.'))
                    ->visible($write)
                    ->action(function (PaymentMethod $record, Action $action): void {
                        abort_unless(Gate::allows('billing.write'), 403);

                        ServiceCall::run($action, fn () => app(PaymentMethodService::class)->detach($record), 'Payment method detached');
                    }),
            ])
            ->emptyStateHeading(__('No payment methods'));
    }
}
