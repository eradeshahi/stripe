<?php

namespace App\Filament\Resources\InvoiceItems;

use App\Billing\Services\InvoiceItemService;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\InvoiceItems\Pages\ManageInvoiceItems;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\BillingActions;
use App\Filament\Support\Currencies;
use App\Filament\Support\NavGroups;
use App\Models\InvoiceItem;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** One-off items waiting to be swept into the customer's next invoice. */
class InvoiceItemResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = InvoiceItem::class;

    protected static ?string $modelLabel = 'pending invoice item';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?string $navigationLabel = 'Invoice items';

    protected static ?int $navigationSort = 21;

    protected static ?string $navigationParentItem = InvoiceResource::class;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('customer')->whereNull('invoice_id');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('description')->placeholder('-')->description(fn (InvoiceItem $r) => $r->id)->searchable(['description', 'id']),
                TextColumn::make('customer')->state(fn (InvoiceItem $r) => $r->customer?->email ?? $r->customer?->name ?? $r->customer_id)
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('customer', fn (Builder $c) => $c
                        ->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"))),
                TextColumn::make('quantity')->alignEnd(),
                TextColumn::make('unit_amount')->label('Unit amount')->alignEnd()
                    ->formatStateUsing(fn ($state, InvoiceItem $r) => Currencies::format($state, $r->currency)),
                TextColumn::make('amount')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state, InvoiceItem $r) => Currencies::format($state, $r->currency)),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('delete')->icon(Heroicon::OutlinedTrash)->color('danger')->requiresConfirmation()
                    ->modalDescription(__('The item will no longer be added to an invoice.'))
                    ->visible(fn () => BillingActions::canWrite())
                    ->action(fn (InvoiceItem $record) => BillingActions::run(
                        'invoiceitem.deleted', fn () => app(InvoiceItemService::class)->delete($record), 'Invoice item deleted',
                    )),
            ])
            ->emptyStateHeading(__('No pending invoice items'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageInvoiceItems::route('/')];
    }
}
