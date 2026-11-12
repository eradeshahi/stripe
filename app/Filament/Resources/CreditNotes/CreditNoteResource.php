<?php

namespace App\Filament\Resources\CreditNotes;

use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\CreditNotes\Pages\ListCreditNotes;
use App\Filament\Resources\CreditNotes\Pages\ViewCreditNote;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Support\NavGroups;
use App\Models\CreditNote;
use BackedEnum;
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

class CreditNoteResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = CreditNote::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 40;

    protected static ?string $navigationLabel = 'Credit notes';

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
        return parent::getEloquentQuery()->with(['invoice', 'customer']);
    }

    public static function money(?int $amount, CreditNote $note): string
    {
        return Money::format((int) $amount, $note->currency);
    }

    private static function statusColor(string $state): string
    {
        return $state === 'issued' ? 'success' : 'gray';
    }

    private static function humanize(?string $value): string
    {
        return $value ? Locale::value($value, true) : '-';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->label('Credit note')->description(fn (CreditNote $r) => $r->id)->searchable(['number', 'id']),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder('-')
                    ->url(fn (CreditNote $r) => $r->invoice ? InvoiceResource::getUrl('view', ['record' => $r->invoice_id]) : null)
                    ->searchable(),
                TextColumn::make('customer')->state(fn (CreditNote $r) => $r->customer?->name ?? $r->customer?->email ?? $r->customer_id)
                    ->description(fn (CreditNote $r) => $r->customer?->email),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => self::statusColor($state)),
                TextColumn::make('type')->badge()->color('gray')->formatStateUsing(fn ($state) => self::humanize($state)),
                TextColumn::make('reason')->formatStateUsing(fn ($state) => self::humanize($state)),
                TextColumn::make('total')->alignEnd()->sortable()->formatStateUsing(fn ($state, CreditNote $r) => self::money($state, $r)),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(['issued' => __('Issued'), 'void' => __('Void')]),
                SelectFilter::make('type')->options(['pre_payment' => __('Pre-payment'), 'post_payment' => __('Post-payment'), 'mixed' => __('Mixed')]),
            ])
            ->recordActions([ViewAction::make(), CreditNoteActions::void()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn ($state, CreditNote $r) => self::money($state, $r);

        return $schema->components([
            Section::make(__('Summary'))->columns(4)->schema([
                TextEntry::make('number'),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color(fn (string $state) => self::statusColor($state)),
                TextEntry::make('type')->formatStateUsing(fn ($state) => self::humanize($state)),
                TextEntry::make('reason')->formatStateUsing(fn ($state) => self::humanize($state)),
                TextEntry::make('invoice.number')->label('Invoice')->placeholder('-')
                    ->url(fn (CreditNote $r) => InvoiceResource::getUrl('view', ['record' => $r->invoice_id])),
                TextEntry::make('customer')->state(fn (CreditNote $r) => $r->customer?->name ?? $r->customer?->email ?? $r->customer_id),
                TextEntry::make('created_at')->label('Created')->localDateTime(),
                TextEntry::make('voided_at')->label('Voided')->localDateTime()->placeholder('-'),
                TextEntry::make('memo')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make(__('Amounts'))->columns(4)->schema([
                TextEntry::make('subtotal')->formatStateUsing($money),
                TextEntry::make('discount_amount')->label('Discounts')->formatStateUsing(fn ($state, CreditNote $r) => self::money(-1 * (int) $state, $r)),
                TextEntry::make('pretax_credit_amounts')->label('Credits applied')
                    ->state(fn (CreditNote $r) => self::money(-array_sum(array_column($r->pretax_credit_amounts ?? [], 'amount')), $r))
                    ->visible(fn (CreditNote $r) => ! empty($r->pretax_credit_amounts)),
                TextEntry::make('tax')->formatStateUsing($money),
                TextEntry::make('total')->weight('bold')->formatStateUsing($money),
                TextEntry::make('pre_payment_amount')->label('Reduced amount due')->formatStateUsing($money),
                TextEntry::make('post_payment_amount')->label('After payment')->formatStateUsing($money),
                TextEntry::make('credit_amount')->label('Credited to balance')->formatStateUsing($money),
                TextEntry::make('out_of_band_amount')->label('Settled outside')->formatStateUsing(fn ($state, CreditNote $r) => self::money((int) $state, $r)),
            ]),
            Section::make(__('Lines'))->schema([
                RepeatableEntry::make('line_rows')->hiddenLabel()
                    ->state(fn (CreditNote $r) => $r->lines()->orderBy('created_at')->orderBy('id')->get()->map(fn ($l) => [
                        'description' => $l->description ?? $l->invoice_line_item_id ?? '-',
                        'quantity' => $l->quantity ?? '-',
                        'amount' => self::money($l->amount, $r),
                        'discount' => $l->discount_amount ? self::money(-$l->discount_amount, $r) : '-',
                        'credits' => $l->pretax_credit_amounts ? self::money(-array_sum(array_column($l->pretax_credit_amounts, 'amount')), $r) : '-',
                        'tax' => $l->tax_amount ? self::money($l->tax_amount, $r) : '-',
                    ])->all())
                    ->table([TableColumn::make(__('Description')), TableColumn::make('Qty'), TableColumn::make(__('Amount')), TableColumn::make(__('Discount')), TableColumn::make(__('Credits applied')), TableColumn::make('Tax')])
                    ->schema([TextEntry::make('description'), TextEntry::make('quantity'), TextEntry::make('amount'), TextEntry::make('discount'), TextEntry::make('credits'), TextEntry::make('tax')]),
            ]),
            Section::make(__('Refund references'))->schema([
                RepeatableEntry::make('refund_rows')->hiddenLabel()
                    ->state(fn (CreditNote $r) => collect($r->refunds ?? [])->map(fn (array $refund) => [
                        'reference' => $refund['reference'] ?? '-', 'status' => match ($refund['status'] ?? null) {
                            'recorded' => __('Recorded'), 'reversed' => __('Reversed'), default => $refund['status'] ?? '-',
                        }, 'amount' => self::money((int) ($refund['amount'] ?? 0), $r),
                    ])->all())
                    ->placeholder(__('No refunds recorded'))
                    ->table([TableColumn::make(__('Reference')), TableColumn::make(__('Status')), TableColumn::make(__('Amount'))])
                    ->schema([TextEntry::make('reference'), TextEntry::make('status'), TextEntry::make('amount')]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCreditNotes::route('/'),
            'view' => ViewCreditNote::route('/{record}'),
        ];
    }
}
