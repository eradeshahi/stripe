<?php

namespace App\Filament\Resources\Invoices;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\LocalDate;
use App\Billing\Support\Locale;
use App\Billing\Support\Money;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Support\NavGroups;
use App\Models\Discount;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\TaxRate;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class InvoiceResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::BILLING;

    protected static ?int $navigationSort = 10;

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

    public static function isPastDue(Invoice $invoice): bool
    {
        return $invoice->status === InvoiceStatus::Open
            && (($invoice->dunning_started_at !== null && $invoice->dunning_ended_at === null)
                || ($invoice->due_date !== null && $invoice->due_date->isPast()));
    }

    public static function statusLabel(Invoice $invoice): string
    {
        return static::isPastDue($invoice) ? 'past due' : $invoice->status->value;
    }

    public static function statusColor(string $state): string
    {
        return match ($state) {
            'paid' => 'success',
            'open' => 'info',
            'past due' => 'warning',
            'uncollectible' => 'danger',
            default => 'gray',
        };
    }

    public static function title(Invoice $invoice): string
    {
        return $invoice->number ?? __('Draft :id', ['id' => $invoice->id]);
    }

    public static function customerName(Invoice $invoice): string
    {
        $customer = $invoice->customer;

        return $invoice->customer_name ?? $customer?->name ?? $invoice->customer_email ?? $customer?->email ?? $invoice->customer_id;
    }

    public static function money(?int $amount, Invoice $invoice): string
    {
        return Money::format((int) $amount, $invoice->currency);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->label('Invoice')->placeholder(__('Draft'))
                    ->description(fn (Invoice $r) => $r->id)
                    ->searchable(['number', 'id']),
                TextColumn::make('customer')->label('Customer')
                    ->state(fn (Invoice $r) => static::customerName($r))
                    ->description(fn (Invoice $r) => $r->customer_email ?? $r->customer?->email)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
                        ->whereLike('customer_email', "%{$search}%")
                        ->orWhereLike('customer_name', "%{$search}%")
                        ->orWhereHas('customer', fn (Builder $c) => $c->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%")))),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))
                    ->state(fn (Invoice $r) => static::statusLabel($r))
                    ->color(fn (string $state) => static::statusColor($state)),
                TextColumn::make('total')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state, Invoice $r) => static::money($state, $r)),
                TextColumn::make('amount_remaining')->label('Remaining')->alignEnd()->sortable()
                    ->formatStateUsing(fn ($state, Invoice $r) => static::money($state, $r)),
                TextColumn::make('collection_method')->label('Collection')->badge()->color('gray')
                    ->formatStateUsing(fn ($state) => Locale::value($state->value ?? $state, true)),
                TextColumn::make('due_date')->localDate()->placeholder('-')->sortable(),
                TextColumn::make('created_at')->label('Created')->localDateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('collection_method')->options([
                    'charge_automatically' => __('Charge automatically'),
                    'send_invoice' => __('Send invoice'),
                ]),
                Filter::make('created')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make(), ActionGroup::make(InvoiceActions::all())]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn (string $field) => fn ($state, Invoice $r) => static::money($state, $r);

        return $schema->components([
            Section::make(__('Summary'))->columns(4)->schema([
                TextEntry::make('number')->placeholder(__('Draft')),
                TextEntry::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))
                    ->state(fn (Invoice $r) => static::statusLabel($r))
                    ->color(fn (string $state) => static::statusColor($state)),
                TextEntry::make('customer')->state(fn (Invoice $r) => static::customerName($r))
                    ->helperText(fn (Invoice $r) => $r->customer_id),
                TextEntry::make('collection_method')->label('Collection')->formatStateUsing(fn ($state) => Locale::value($state->value ?? $state, true)),
                TextEntry::make('billing_reason')->label('Reason')->formatStateUsing(fn ($state) => Locale::value($state->value ?? (string) $state, true))->placeholder('-'),
                TextEntry::make('subscription_id')->label('Subscription')->placeholder('-')->copyable(),
                TextEntry::make('created_at')->label('Created')->localDateTime(),
                TextEntry::make('finalized_at')->label('Finalized')->localDateTime()->placeholder('-'),
                TextEntry::make('due_date')->localDate()->placeholder('-'),
                TextEntry::make('paid_at')->label('Paid')->localDateTime()->placeholder('-'),
                TextEntry::make('voided_at')->label('Voided')->localDateTime()->placeholder('-'),
                TextEntry::make('marked_uncollectible_at')->label('Marked uncollectible')->localDateTime()->placeholder('-'),
                TextEntry::make('description')->label('Memo')->placeholder('-')->columnSpanFull(),
                TextEntry::make('last_payment_error')->label('Last payment error')->color('danger')
                    ->state(fn (Invoice $r) => $r->last_payment_error ? trim(($r->last_payment_error['code'] ?? '').' '.($r->last_payment_error['message'] ?? '')) : null)
                    ->visible(fn (Invoice $r) => ! empty($r->last_payment_error))->columnSpanFull(),
            ]),

            Section::make(__('Amounts'))->columns(4)->schema([
                TextEntry::make('subtotal')->formatStateUsing($money('subtotal')),
                TextEntry::make('total_discount_amount')->label('Discounts')->formatStateUsing(fn ($state, Invoice $r) => static::money(-1 * (int) $state, $r)),
                TextEntry::make('total_pretax_credit_amounts')->label('Credits applied')
                    ->state(fn (Invoice $r) => static::money(-array_sum(array_column($r->total_pretax_credit_amounts ?? [], 'amount')), $r))
                    ->visible(fn (Invoice $r) => ! empty($r->total_pretax_credit_amounts)),
                TextEntry::make('tax')->formatStateUsing($money('tax')),
                TextEntry::make('total')->weight('bold')->formatStateUsing($money('total')),
                TextEntry::make('amount_due')->formatStateUsing($money('amount_due')),
                TextEntry::make('amount_paid')->formatStateUsing($money('amount_paid')),
                TextEntry::make('amount_remaining')->label('Remaining')->weight('bold')->formatStateUsing($money('amount_remaining')),
                TextEntry::make('credit_notes')->label('Credit notes')
                    ->state(fn (Invoice $r) => static::money($r->pre_payment_credit_notes_amount + $r->post_payment_credit_notes_amount, $r)),
            ]),

            Section::make(__('Line items'))->schema([
                RepeatableEntry::make('line_rows')->hiddenLabel()
                    ->state(fn (Invoice $r) => $r->lines()->orderBy('created_at')->orderBy('id')->get()->map(fn ($l) => [
                        'description' => $l->description.($l->proration ? ' '.__('(proration)') : ''),
                        'period' => $l->period_start && $l->period_end ? LocalDate::date($l->period_start).' - '.LocalDate::date($l->period_end) : '-',
                        'quantity' => $l->quantity,
                        'unit_amount' => $l->unit_amount !== null ? static::money($l->unit_amount, $r) : '-',
                        'amount' => static::money($l->chargedAmount(), $r),
                        'discount' => $l->discount_amount ? static::money(-$l->discount_amount, $r) : '-',
                        'tax' => $l->tax_amount ? static::money($l->tax_amount, $r) : '-',
                        'total' => static::money($l->total(), $r),
                    ])->all())
                    ->table([
                        TableColumn::make(__('Description')), TableColumn::make(__('Period')), TableColumn::make('Qty'),
                        TableColumn::make(__('Unit price')), TableColumn::make(__('Amount')), TableColumn::make(__('Discount')),
                        TableColumn::make('Tax'), TableColumn::make(__('Total')),
                    ])
                    ->schema([
                        TextEntry::make('description'), TextEntry::make('period'), TextEntry::make('quantity'),
                        TextEntry::make('unit_amount'), TextEntry::make('amount'), TextEntry::make('discount'),
                        TextEntry::make('tax'), TextEntry::make('total'),
                    ]),
            ]),

            Grid::make(2)->schema([
                Section::make(__('Discounts'))->schema([
                    RepeatableEntry::make('discount_rows')->hiddenLabel()
                        ->state(fn (Invoice $r) => static::discountRows($r))
                        ->placeholder(__('No discounts applied'))
                        ->table([TableColumn::make(__('Coupon')), TableColumn::make(__('Discount')), TableColumn::make(__('Amount'))])
                        ->schema([TextEntry::make('coupon'), TextEntry::make('discount'), TextEntry::make('amount')]),
                ]),
                Section::make(__('Tax'))->schema([
                    RepeatableEntry::make('tax_rows')->hiddenLabel()
                        ->state(fn (Invoice $r) => static::taxRows($r))
                        ->placeholder(__('No tax applied'))
                        ->table([TableColumn::make(__('Tax rate')), TableColumn::make(__('Behavior')), TableColumn::make(__('Amount'))])
                        ->schema([TextEntry::make('rate'), TextEntry::make('behavior'), TextEntry::make('amount')]),
                ]),
            ]),

            Section::make(__('Payment requests'))
                ->description(__('Collection requests sent to the merchant webhook, and where the invoice stands in the grace window and dunning schedule.'))
                ->schema([
                    Grid::make(4)->schema([
                        TextEntry::make('payment_request_count')->label('Requests sent'),
                        TextEntry::make('grace_ends_at')->label('Grace ends')->localDateTime()->placeholder('-'),
                        TextEntry::make('next_payment_request_at')->label('Next request')->localDateTime()->placeholder('-'),
                        TextEntry::make('dunning')->label('Dunning')
                            ->state(fn (Invoice $r) => match (true) {
                                $r->dunning_started_at === null => __('Not started'),
                                $r->dunning_ended_at !== null => __('Ended :when', ['when' => $r->dunning_ended_at->diffForHumans()]),
                                default => __('Since :when', ['when' => $r->dunning_started_at->diffForHumans()]),
                            }),
                    ]),
                    RepeatableEntry::make('request_rows')->hiddenLabel()
                        ->state(fn (Invoice $r) => static::requestRows($r))
                        ->placeholder(__('No payment requests yet'))
                        ->table([TableColumn::make(__('Attempt')), TableColumn::make(__('Phase')), TableColumn::make(__('Requested')), TableColumn::make(__('Deadline')), TableColumn::make(__('Last error'))])
                        ->schema([TextEntry::make('attempt'), TextEntry::make('phase'), TextEntry::make('requested_at'), TextEntry::make('deadline_at'), TextEntry::make('error')]),
                ]),

            Section::make(__('Payments'))->schema([
                RepeatableEntry::make('payment_rows')->hiddenLabel()
                    ->state(fn (Invoice $r) => static::paymentRows($r))
                    ->placeholder(__('No payments recorded'))
                    ->table([TableColumn::make(__('Date')), TableColumn::make(__('Source')), TableColumn::make(__('Reference')), TableColumn::make(__('Status')), TableColumn::make(__('Amount'))])
                    ->schema([TextEntry::make('date'), TextEntry::make('source'), TextEntry::make('reference'), TextEntry::make('status'), TextEntry::make('amount')]),
            ]),

            Section::make(__('Credit notes'))->schema([
                RepeatableEntry::make('credit_note_rows')->hiddenLabel()
                    ->state(fn (Invoice $r) => $r->creditNotes()->latest('created_at')->get()->map(fn ($n) => [
                        'number' => $n->number, 'status' => $n->status, 'reason' => $n->reason ? Locale::value($n->reason, true) : '-',
                        'total' => static::money($n->total, $r), 'date' => LocalDate::dateTime($n->created_at),
                    ])->all())
                    ->placeholder(__('No credit notes'))
                    ->table([TableColumn::make(__('Number')), TableColumn::make(__('Status')), TableColumn::make(__('Reason')), TableColumn::make(__('Total')), TableColumn::make(__('Date'))])
                    ->schema([TextEntry::make('number'), TextEntry::make('status'), TextEntry::make('reason'), TextEntry::make('total'), TextEntry::make('date')]),
            ]),
        ]);
    }

    /** @return list<array<string, string>> */
    private static function discountRows(Invoice $invoice): array
    {
        $amounts = collect($invoice->total_discount_amounts ?? []);

        if ($amounts->isEmpty()) {
            return [];
        }

        $discounts = Discount::query()->with('coupon')->whereIn('id', $amounts->pluck('discount'))->get()->keyBy('id');

        return $amounts->map(fn (array $row) => [
            'coupon' => $discounts->get($row['discount'])?->coupon?->name ?? $discounts->get($row['discount'])?->coupon_id ?? '-',
            'discount' => $row['discount'],
            'amount' => static::money(-1 * (int) $row['amount'], $invoice),
        ])->all();
    }

    /** @return list<array<string, string>> */
    private static function taxRows(Invoice $invoice): array
    {
        $taxes = collect($invoice->total_taxes ?? []);

        if ($taxes->isEmpty()) {
            return [];
        }

        $rates = TaxRate::query()->whereIn('id', $taxes->pluck('tax_rate'))->get()->keyBy('id');

        return $taxes->map(fn (array $row) => [
            'rate' => ($rates[$row['tax_rate']]->display_name ?? $row['tax_rate']).($rates->has($row['tax_rate']) ? ' ('.rtrim(rtrim((string) $rates[$row['tax_rate']]->percentage, '0'), '.').'%)' : ''),
            'behavior' => ($row['inclusive'] ?? false) ? 'inclusive' : 'exclusive',
            'amount' => static::money((int) $row['amount'], $invoice),
        ])->all();
    }

    /** @return list<array<string, string>> */
    private static function requestRows(Invoice $invoice): array
    {
        return Event::query()
            ->where('type', 'invoice.payment_requested')->where('object_id', $invoice->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(function ($event): array {
                $request = $event->data['payment_request'] ?? [];
                $at = fn (?int $ts) => $ts ? LocalDate::dateTime(CarbonImmutable::createFromTimestamp($ts)) : '-';

                return [
                    'attempt' => (string) ($request['attempt'] ?? '-'),
                    'phase' => (string) ($request['phase'] ?? '-'),
                    'requested_at' => $at($request['requested_at'] ?? $event->created_at?->getTimestamp()),
                    'deadline_at' => $at($request['deadline_at'] ?? null),
                    'error' => ($request['last_payment_error']['code'] ?? null) ?: '-',
                ];
            })->all();
    }

    /** @return list<array<string, string>> */
    private static function paymentRows(Invoice $invoice): array
    {
        $recorded = $invoice->invoicePayments()->orderBy('paid_at')->get()->map(fn ($p) => [
            'at' => $p->paid_at, 'date' => LocalDate::dateTime($p->paid_at),
            'source' => $p->out_of_band ? __('Out of band') : __('Reported'), 'reference' => $p->reference ?? '-',
            'status' => Locale::value('paid'), 'amount' => static::money($p->amount, $invoice),
        ]);

        $attempts = $invoice->payments()->orderBy('created_at')->get()->map(fn ($p) => [
            'at' => $p->created_at, 'date' => LocalDate::dateTime($p->created_at),
            'source' => __('Provider: :name', ['name' => $p->provider]), 'reference' => $p->provider_reference ?? $p->id,
            'status' => Locale::value($p->status).($p->failure_code ? " ({$p->failure_code})" : ''), 'amount' => static::money($p->amount, $invoice),
        ]);

        return $recorded->concat($attempts)->sortBy('at')->map(fn (array $row) => collect($row)->except('at')->all())->values()->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'view' => ViewInvoice::route('/{record}'),
        ];
    }
}
