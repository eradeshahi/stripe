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
use App\Models\Refund;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class PaymentResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::PAYMENTS;

    protected static ?int $navigationSort = 20;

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

    /** Money billing does not keep (payment.requires_refund) and that is not fully refunded yet. */
    private static function needsRefund(Payment $payment): bool
    {
        return $payment->requires_refund_at !== null;
    }

    private static function refundRequiredMessage(Payment $r): string
    {
        if ($r->overCollectedAmount() > 0) {
            return __('The gateway collected :over more than the payment reported under its reference. Refund that difference at the gateway and record the refund here.', [
                'over' => self::money($r->overCollectedAmount(), $r),
            ]);
        }

        if ($r->isHeldUnreversed()) {
            return __('The bank confirmed this payment but refused to reverse it after it was rejected here, so the money is still at the bank. Refund it in the bank panel and record the refund here.');
        }

        if (! $r->isUnkeptMismatch()) {
            return __('This payment was collected for an invoice that no longer needs it. Refund it at the gateway and record the refund here.');
        }

        return __('The gateway reported :amount instead of :expected and it was not refunded. Refund it in the gateway panel.', [
            'amount' => ($r->provider_details['reported_amount'] ?? null) === null ? '-' : Money::format($r->collectedAmount(), $r->collectedCurrency()),
            'expected' => self::money($r->amount, $r),
        ]);
    }

    /** @return array<string, string> */
    private static function providerDetails(Payment $payment): array
    {
        $labels = [
            'ref_num' => __('Reference number (RefNum)'), 'trace_no' => __('Trace number'), 'rrn' => 'RRN',
            'reported_amount' => __('Amount reported by the gateway'), 'reported_currency' => __('Currency reported by the gateway'),
            'over_collected_amount' => __('Collected beyond the reported payment'),
        ];

        return collect($payment->provider_details ?? [])
            ->mapWithKeys(fn ($value, $key) => [$labels[$key] ?? $key => match (true) {
                $value === null => '-',
                $key === 'reported_amount' => Money::format((int) $value, (string) ($payment->provider_details['reported_currency'] ?? $payment->currency)),
                $key === 'over_collected_amount' => Money::format((int) $value, $payment->currency),
                default => (string) $value,
            }])
            ->all();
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
                    ->color(fn ($state) => self::statusColor($state->value ?? $state))
                    ->description(fn (Payment $r) => self::needsRefund($r) ? __('Refund required') : null),
                TextColumn::make('amount')->alignEnd()->sortable()->formatStateUsing(fn ($state, Payment $r) => self::money($state, $r)),
                TextColumn::make('refunded_amount')->label('Refunded')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state, Payment $r) => $state ? Money::format((int) $state, $r->collectedCurrency()) : '-'),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->filters([
                Filter::make('requires_refund')->label(__('Refund required'))->toggle()
                    ->query(fn (Builder $query) => $query->whereNotNull('requires_refund_at')),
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
                TextEntry::make('refunded_amount')->label('Refunded')->formatStateUsing(fn ($state, Payment $r) => Money::format((int) $state, $r->collectedCurrency())),
                TextEntry::make('customer')->state(fn (Payment $r) => self::customerName($r)),
                TextEntry::make('invoice.number')->label('Invoice')->placeholder('-')
                    ->url(fn (Payment $r) => InvoiceResource::getUrl('view', ['record' => $r->invoice_id])),
                TextEntry::make('provider'),
                TextEntry::make('provider_reference')->label('Provider reference')->placeholder('-')->copyable(),
                TextEntry::make('created_at')->label('Created')->localDateTime(),
                TextEntry::make('updated_at')->label('Updated')->localDateTime(),
                TextEntry::make('failure')->color('danger')->placeholder('-')->columnSpan(2)
                    ->state(fn (Payment $r) => $r->failure_code ? trim("{$r->failure_code} {$r->failure_message}") : null),
                TextEntry::make('refund_required')->hiddenLabel()->color('danger')->weight('bold')->columnSpanFull()
                    ->visible(fn (Payment $r) => self::needsRefund($r))
                    ->state(fn (Payment $r) => self::refundRequiredMessage($r)),
            ]),
            Section::make(__('Gateway details'))->visible(fn (Payment $r) => filled($r->provider_details))->schema([
                KeyValueEntry::make('provider_details')->hiddenLabel()->keyLabel(__('Key'))->valueLabel(__('Value'))
                    ->state(fn (Payment $r) => self::providerDetails($r)),
            ]),
            Section::make(__('Refunds'))->schema([
                RepeatableEntry::make('refund_rows')->hiddenLabel()
                    ->state(fn (Payment $r) => $r->refunds()->orderBy('created_at')->get()->map(fn ($refund) => [
                        'reference' => $refund->reference,
                        'status' => $refund->status->value,
                        'via' => match ($refund->issued_via) {
                            Refund::VIA_GATEWAY => __('Issued at the gateway'),
                            Refund::VIA_MIRRORED => __('Made at the gateway'),
                            default => __('Recorded by you'),
                        },
                        'reason' => $refund->reason ? Locale::value($refund->reason, true) : '-',
                        'amount' => Money::format($refund->amount, $refund->currency),
                        'date' => LocalDate::dateTime($refund->created_at),
                    ])->all())
                    ->placeholder(__('No refunds recorded'))
                    ->table([TableColumn::make(__('Reference')), TableColumn::make(__('Status')), TableColumn::make(__('Issued via')), TableColumn::make(__('Reason')), TableColumn::make(__('Amount')), TableColumn::make(__('Date'))])
                    ->schema([TextEntry::make('reference'), TextEntry::make('status'), TextEntry::make('via'), TextEntry::make('reason'), TextEntry::make('amount'), TextEntry::make('date')]),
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
