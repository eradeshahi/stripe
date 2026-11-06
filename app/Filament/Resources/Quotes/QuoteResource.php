<?php

namespace App\Filament\Resources\Quotes;

use App\Billing\Support\Money;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Support\NavGroups;
use App\Models\Quote;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class QuoteResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = Quote::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 25;

    protected static ?string $recordTitleAttribute = 'number';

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

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('customer');
    }

    public static function money(?int $amount, Quote $quote): string
    {
        return Money::format((int) $amount, $quote->currency);
    }

    private static function statusColor(string $state): string
    {
        return match ($state) {
            'open' => 'info', 'accepted' => 'success', 'canceled' => 'gray', default => 'warning',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->label('Quote')->placeholder(__('Draft'))->description(fn (Quote $r) => $r->id)->searchable(['number', 'id']),
                TextColumn::make('customer')->state(fn (Quote $r) => $r->customer?->name ?? $r->customer?->email ?? $r->customer_id)
                    ->description(fn (Quote $r) => $r->customer?->email),
                TextColumn::make('status')->badge()->color(fn (string $state) => self::statusColor($state)),
                TextColumn::make('amount_total')->label('Total')->alignEnd()->sortable()->formatStateUsing(fn ($state, Quote $r) => self::money($state, $r)),
                TextColumn::make('expires_at')->label('Expires')->dateTime()->sortable(),
                TextColumn::make('created_at')->label('Created')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['draft' => __('Draft'), 'open' => __('Open'), 'accepted' => __('Accepted'), 'canceled' => __('Canceled')]),
            ])
            ->recordActions([ViewAction::make(), ActionGroup::make([QuoteActions::finalize(), QuoteActions::link(), QuoteActions::accept(), QuoteActions::cancel()])]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn ($state, Quote $r) => self::money($state, $r);

        return $schema->components([
            Section::make(__('Summary'))->columns(4)->schema([
                TextEntry::make('number')->placeholder(__('Draft')),
                TextEntry::make('status')->badge()->color(fn (string $state) => self::statusColor($state)),
                TextEntry::make('customer')->state(fn (Quote $r) => $r->customer?->name ?? $r->customer?->email ?? $r->customer_id),
                TextEntry::make('collection_method')->formatStateUsing(fn ($state) => str_replace('_', ' ', $state)),
                TextEntry::make('expires_at')->label('Expires')->dateTime(),
                TextEntry::make('finalized_at')->label('Finalized')->dateTime()->placeholder('-'),
                TextEntry::make('accepted_at')->label('Accepted')->dateTime()->placeholder('-'),
                TextEntry::make('canceled_at')->label('Canceled')->dateTime()->placeholder('-'),
                TextEntry::make('subscription_id')->label('Subscription')->placeholder('-')
                    ->url(fn (Quote $r) => $r->subscription_id ? SubscriptionResource::getUrl('view', ['record' => $r->subscription_id]) : null),
                TextEntry::make('invoice_id')->label('Invoice')->placeholder('-')
                    ->url(fn (Quote $r) => $r->invoice_id ? InvoiceResource::getUrl('view', ['record' => $r->invoice_id]) : null),
                TextEntry::make('header')->placeholder('-')->columnSpan(2),
                TextEntry::make('description')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make(__('Amounts'))->columns(4)->schema([
                TextEntry::make('amount_subtotal')->label('Subtotal')->formatStateUsing($money),
                TextEntry::make('amount_discount')->label('Discount')->formatStateUsing(fn ($state, Quote $r) => self::money(-1 * (int) $state, $r)),
                TextEntry::make('amount_tax')->label('Tax')->formatStateUsing($money),
                TextEntry::make('amount_total')->label('Total')->weight('bold')->formatStateUsing($money),
                TextEntry::make('upfront')->label('Due on acceptance')
                    ->state(fn (Quote $r) => self::money($r->computed['upfront']['amount_total'] ?? 0, $r)),
                TextEntry::make('recurring')->label('Then recurring')->placeholder('-')
                    ->state(fn (Quote $r) => ($c = $r->computed['recurring'] ?? null)
                        ? self::money($c['amount_total'], $r).' every '.($c['interval_count'] > 1 ? $c['interval_count'].' '.$c['interval'].'s' : $c['interval'])
                        : null),
            ]),
            Section::make(__('Line items'))->schema([
                RepeatableEntry::make('line_rows')->hiddenLabel()
                    ->state(fn (Quote $r) => $r->lineItems()->get()->map(fn ($l) => [
                        'description' => $l->description.($l->recurring ? ' (recurring)' : ''),
                        'quantity' => $l->quantity ?? '-',
                        'amount' => self::money($l->amount_subtotal, $r),
                        'discount' => $l->amount_discount ? self::money(-$l->amount_discount, $r) : '-',
                        'total' => self::money($l->amount_total, $r),
                    ])->all())
                    ->table([TableColumn::make(__('Description')), TableColumn::make('Qty'), TableColumn::make(__('Amount')), TableColumn::make(__('Discount')), TableColumn::make(__('Total'))])
                    ->schema([TextEntry::make('description'), TextEntry::make('quantity'), TextEntry::make('amount'), TextEntry::make('discount'), TextEntry::make('total')]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuotes::route('/'),
            'view' => ViewQuote::route('/{record}'),
        ];
    }
}
