<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Services\EntitlementService;
use App\Filament\Support\ServiceCall;
use App\Models\Customer;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class EntitlementsRelationManager extends RelationManager
{
    protected static string $relationship = 'activeEntitlements';

    protected static ?string $title = 'Entitlements';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('feature'))
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                Action::make('recompute')->label('Recompute')->icon('heroicon-o-arrow-path')->color('gray')
                    ->visible(fn () => Gate::allows('billing.write'))
                    ->modalDescription('Recalculates the features this customer has from their subscriptions.')
                    ->requiresConfirmation()
                    ->action(function (Action $action): void {
                        /** @var Customer $customer */
                        $customer = $this->getOwnerRecord();

                        $changed = ServiceCall::run($action, fn () => app(EntitlementService::class)->sync($customer));
                        Notification::make()->success()->title($changed ? 'Entitlements updated' : 'Entitlements were already up to date')->send();
                    }),
            ])
            ->columns([
                TextColumn::make('feature.name')->label('Feature'),
                TextColumn::make('feature.lookup_key')->label('Lookup key')->copyable(),
                TextColumn::make('created_at')->label('Since')->dateTime()->sortable(),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->emptyStateHeading('No active entitlements')
            ->emptyStateDescription('Customers get features from subscriptions that are active, trialing or past due.');
    }
}
