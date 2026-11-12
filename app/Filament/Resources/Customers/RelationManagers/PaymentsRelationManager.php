<?php

namespace App\Filament\Resources\Customers\RelationManagers;

use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Payment;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Payments');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('invoice:id,number'))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(5)
            ->paginated([5, 10, 25])
            ->columns([
                TextColumn::make('amount')->formatStateUsing(fn ($state, Payment $p) => Money::format((int) $state, $p->currency)),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => Locale::value($state->value, true))
                    ->color(fn ($state) => match ($state->value) {
                        'succeeded' => 'success',
                        'failed' => 'danger',
                        'pending', 'requires_action' => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (Payment $p) => $p->failure_message ?? ($p->requires_refund_at ? __('Refund required') : null)),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder('-'),
                TextColumn::make('provider')->badge()->color('gray')->formatStateUsing(fn ($state) => Locale::value($state)),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Date')->localDateTime()->sortable(),
            ])
            ->recordUrl(fn (Payment $p) => PaymentResource::getUrl('view', ['record' => $p]))
            ->emptyStateHeading(__('No payments'));
    }
}
