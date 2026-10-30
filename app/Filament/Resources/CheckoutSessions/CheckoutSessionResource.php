<?php

namespace App\Filament\Resources\CheckoutSessions;

use App\Billing\Services\CheckoutService;
use App\Filament\Resources\CheckoutSessions\Pages\ManageCheckoutSessions;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\CheckoutSession;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class CheckoutSessionResource extends Resource
{
    protected static ?string $model = CheckoutSession::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Checkout sessions';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn (?int $state, CheckoutSession $record) => $state === null ? '-' : number_format($state / 100, 2).' '.strtoupper($record->currency);

        return $schema->components([
            TextEntry::make('id')->copyable(),
            TextEntry::make('status')->badge(),
            TextEntry::make('payment_status')->badge(),
            TextEntry::make('customer_email')->placeholder('-'),
            TextEntry::make('customer_id')->label('Customer')->placeholder('-'),
            TextEntry::make('subscription_id')->label('Subscription')->placeholder('-'),
            TextEntry::make('amount_total')->label('Total')->formatStateUsing($money),
            TextEntry::make('client_reference')->placeholder('-'),
            TextEntry::make('success_url'),
            TextEntry::make('expires_at')->dateTime(),
            TextEntry::make('completed_at')->dateTime()->placeholder('-'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('id')->label('ID')->searchable()->copyable(),
                TextColumn::make('customer_email')->label('Customer')->searchable()->placeholder('-'),
                TextColumn::make('status')->badge()->color(fn (string $state) => match ($state) {
                    'complete' => 'success', 'expired' => 'gray', default => 'warning',
                }),
                TextColumn::make('payment_status')->badge(),
                TextColumn::make('amount_total')->label('Total')
                    ->formatStateUsing(fn (int $state, CheckoutSession $r) => number_format($state / 100, 2).' '.strtoupper($r->currency)),
                TextColumn::make('expires_at')->since(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['open' => 'Open', 'complete' => 'Complete', 'expired' => 'Expired']),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('expire')->icon(Heroicon::OutlinedXCircle)->color('danger')->requiresConfirmation()
                    ->visible(fn (CheckoutSession $r) => $r->isOpen() && Gate::allows('billing.write'))
                    ->action(fn (CheckoutSession $record, Action $action) => ServiceCall::run($action, function () use ($record): void {
                        Gate::authorize('billing.write');
                        app(CheckoutService::class)->expire($record);
                    }, 'Session expired')),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageCheckoutSessions::route('/')];
    }
}
