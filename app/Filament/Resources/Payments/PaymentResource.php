<?php

namespace App\Filament\Resources\Payments;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Payments\Pages\ViewPayment;
use App\Filament\Support\NavGroups;
use App\Models\Payment;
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

class PaymentResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 30;

    protected static ?string $recordTitleAttribute = 'id';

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

    private static function money(?int $amount, Payment $payment): string
    {
        return Money::format((int) $amount, $payment->currency);
    }

    private static function statusColor(string $state): string
    {
        return match ($state) {
            'succeeded' => 'success',
            'failed' => 'danger',
            'pending', 'requires_action' => 'warning',
            default => 'gray',
        };
    }

    private static function customerName(Payment $payment): string
    {
        return $payment->customer?->name ?? $payment->customer?->email ?? $payment->customer_id;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('Payment')->copyable()->searchable()
                    ->description(fn (Payment $r) => $r->provider_reference),
                TextColumn::make('customer')->state(fn (Payment $r) => self::customerName($r))
                    ->description(fn (Payment $r) => $r->customer?->email),
                TextColumn::make('invoice.number')->label('Invoice')->placeholder('-')
                    ->url(fn (Payment $r) => $r->invoice ? InvoiceResource::getUrl('view', ['record' => $r->invoice_id]) : null),
                TextColumn::make('provider')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->color('gray'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => Locale::value($state->value ?? $state, true))
                    ->color(fn ($state) => self::statusColor($state->value ?? $state)),
                TextColumn::make('amount')->alignEnd()->sortable()->formatStateUsing(fn ($state, Payment $r) => self::money($state, $r)),
                TextColumn::make('refunded_amount')->label('Refunded')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state, Payment $r) => $state ? self::money($state, $r) : '-'),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(PaymentStatus::cases())->mapWithKeys(fn ($s) => [$s->value => ucfirst(Locale::value($s->value, true))])->all()),
                SelectFilter::make('provider')->options(fn () => Payment::query()->distinct()->pluck('provider', 'provider')->all()),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Summary'))->columns(4)->schema([
                TextEntry::make('id')->copyable(),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn ($state) => Locale::value($state->value ?? $state, true))
                    ->color(fn ($state) => self::statusColor($state->value ?? $state)),
                TextEntry::make('amount')->formatStateUsing(fn ($state, Payment $r) => self::money($state, $r)),
                TextEntry::make('refunded_amount')->label('Refunded')->formatStateUsing(fn ($state, Payment $r) => self::money($state, $r)),
                TextEntry::make('customer')->state(fn (Payment $r) => self::customerName($r)),
                TextEntry::make('invoice.number')->label('Invoice')->placeholder('-')
                    ->url(fn (Payment $r) => InvoiceResource::getUrl('view', ['record' => $r->invoice_id])),
                TextEntry::make('provider'),
                TextEntry::make('provider_reference')->label('Provider reference')->placeholder('-')->copyable(),
                TextEntry::make('created_at')->label('Created')->localDateTime(),
                TextEntry::make('updated_at')->label('Updated')->localDateTime(),
                TextEntry::make('failure')->color('danger')->placeholder('-')->columnSpan(2)
                    ->state(fn (Payment $r) => $r->failure_code ? trim("{$r->failure_code} {$r->failure_message}") : null),
            ]),
            Section::make(__('Refunds'))->schema([
                RepeatableEntry::make('refund_rows')->hiddenLabel()
                    ->state(fn (Payment $r) => $r->refunds()->orderBy('created_at')->get()->map(fn ($refund) => [
                        'reference' => $refund->reference,
                        'status' => $refund->status->value,
                        'reason' => $refund->reason ? Locale::value($refund->reason, true) : '-',
                        'amount' => self::money($refund->amount, $r),
                        'date' => LocalDate::dateTime($refund->created_at),
                    ])->all())
                    ->placeholder(__('No refunds recorded'))
                    ->table([TableColumn::make(__('Reference')), TableColumn::make(__('Status')), TableColumn::make(__('Reason')), TableColumn::make(__('Amount')), TableColumn::make(__('Date'))])
                    ->schema([TextEntry::make('reference'), TextEntry::make('status'), TextEntry::make('reason'), TextEntry::make('amount'), TextEntry::make('date')]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
            'view' => ViewPayment::route('/{record}'),
        ];
    }
}
