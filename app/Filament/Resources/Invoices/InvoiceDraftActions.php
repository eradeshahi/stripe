<?php

namespace App\Filament\Resources\Invoices;

use App\Billing\Enums\BillingReason;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Services\InvoiceItemService;
use App\Billing\Services\InvoiceService;
use App\Billing\Support\Amount;
use App\Filament\Resources\InvoiceItems\InvoiceLineForm;
use App\Filament\Support\BillingActions;
use App\Filament\Support\Currencies;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLineItem;
use App\Models\TaxRate;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/** Manual invoice drafting: create a draft, edit its lines, delete it. Lines can only change while the invoice is a draft. */
final class InvoiceDraftActions
{
    private const TOTALS = ['subtotal', 'tax', 'total'];

    /** @return list<Action> */
    public static function lineActions(): array
    {
        return [self::addLine(), self::editLine(), self::removeLine(), self::deleteDraft()];
    }

    private static function isDraft(Invoice $invoice): bool
    {
        return BillingActions::canWrite() && $invoice->status === InvoiceStatus::Draft;
    }

    /** @param  string|null  $customerId  fixes the customer (customer page); otherwise it is picked in the form */
    public static function create(?string $customerId = null): Action
    {
        return Action::make('createInvoice')->label('New invoice')->icon(Heroicon::OutlinedPlus)
            ->modalHeading(__('Create draft invoice'))->modalWidth('2xl')
            ->visible(fn () => BillingActions::canWrite())
            ->schema([
                Select::make('customer')->searchable()->required()->visible($customerId === null)
                    ->getSearchResultsUsing(fn (string $search) => Customer::query()
                        ->where(fn (Builder $q) => $q->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%"))
                        ->limit(50)->get()->mapWithKeys(fn (Customer $c) => [$c->id => $c->email ?? $c->name ?? $c->id])->all())
                    ->getOptionLabelUsing(fn ($value) => ($c = Customer::query()->find($value))?->email ?? $c?->name ?? $value),
                Select::make('collection_method')->label('Collection')->required()->live()->default('charge_automatically')
                    ->options(['charge_automatically' => __('Charge automatically (payment requested from your system)'), 'send_invoice' => __('Send invoice (customer pays by the due date)')]),
                TextInput::make('days_until_due')->numeric()->integer()->minValue(1)->maxValue(3650)
                    ->visible(fn (Get $get) => $get('collection_method') === 'send_invoice')->helperText(__('Set this or a due date, not both.')),
                DatePicker::make('due_date')->minDate(now()->startOfDay())
                    ->visible(fn (Get $get) => $get('collection_method') === 'send_invoice'),
                Select::make('currency')->options(Currencies::options())->searchable()->placeholder(__('Customer or account default')),
                Textarea::make('description')->label('Memo')->maxLength(5000)->rows(2),
                Textarea::make('footer')->maxLength(5000)->rows(2),
                Select::make('pending_invoice_items_behavior')->label('Pending invoice items')->required()->default('exclude')
                    ->options(['exclude' => __('Leave pending'), 'include' => __('Add to this invoice')])
                    ->helperText(__('One-off items already waiting for this customer.')),
            ])
            ->action(function (array $data, Action $action) use ($customerId): void {
                $invoice = null;

                $ok = BillingActions::run('invoice.drafted', function () use ($customerId, $data, &$invoice): Invoice {
                    $customer = Customer::query()->find($customerId ?? $data['customer'])
                        ?? throw BillingException::missing('No such customer.', 'customer');
                    $sendInvoice = $data['collection_method'] === 'send_invoice';

                    if ($sendInvoice && filled($data['days_until_due'] ?? null) && filled($data['due_date'] ?? null)) {
                        throw BillingException::invalid('Set either days until due or a due date, not both.', 'due_date');
                    }

                    $payload = [
                        'collection_method' => $data['collection_method'],
                        'pending_invoice_items_behavior' => $data['pending_invoice_items_behavior'] ?? 'exclude',
                    ];

                    foreach (['currency', 'description', 'footer'] as $key) {
                        if (filled($data[$key] ?? null)) {
                            $payload[$key] = $data[$key];
                        }
                    }

                    if ($sendInvoice && filled($data['days_until_due'] ?? null)) {
                        $payload['days_until_due'] = (int) $data['days_until_due'];
                    }

                    if ($sendInvoice && filled($data['due_date'] ?? null)) {
                        $payload['due_date'] = CarbonImmutable::parse($data['due_date'])->endOfDay();
                    }

                    return $invoice = app(InvoiceService::class)->createDraft($customer, $payload);
                }, 'Draft invoice created');

                if ($ok && $invoice && $action->getLivewire() instanceof ListRecords) {
                    $action->redirect(InvoiceResource::getUrl('view', ['record' => $invoice]));
                }
            });
    }

    public static function addLine(): Action
    {
        return Action::make('addLine')->label('Add line')->icon(Heroicon::OutlinedPlusCircle)
            ->modalHeading(__('Add line to draft invoice'))
            ->visible(fn (Invoice $record) => self::isDraft($record))
            ->schema(fn (Invoice $record) => [
                Select::make('pending_item')->label('Pending invoice item')->searchable()->live()
                    ->helperText(__('Optional. Attach a one-off item that is waiting for this customer, or leave empty to create a new line below.'))
                    ->options(fn () => InvoiceItem::query()->whereNull('invoice_id')
                        ->where('customer_id', $record->customer_id)->where('currency', $record->currency)
                        ->limit(50)->get()
                        ->mapWithKeys(fn (InvoiceItem $i) => [$i->id => ($i->description ?: $i->id).' - '.Currencies::format($i->amount, $i->currency)])->all()),
                ...array_map(
                    fn ($field) => $field->hidden(fn (Get $get) => filled($get('pending_item'))),
                    InvoiceLineForm::fields($record->currency),
                ),
            ])
            ->action(fn (Invoice $record, array $data) => BillingActions::run(
                'invoice.line_added',
                fn () => app(InvoiceItemService::class)->editLines($record, add: [filled($data['pending_item'] ?? null)
                    ? ['invoice_item' => $data['pending_item']]
                    : InvoiceLineForm::payload($data, $record->currency)]),
                'Line added', $record, self::TOTALS,
            ));
    }

    public static function editLine(): Action
    {
        return Action::make('editLine')->label('Edit line')->icon(Heroicon::OutlinedPencilSquare)
            ->modalHeading(__('Edit invoice line'))
            ->visible(fn (Invoice $record) => self::isDraft($record) && $record->lines()->exists())
            ->schema(fn (Invoice $record) => [
                Select::make('line')->required()->live()->options(self::lineOptions($record))
                    ->afterStateUpdated(function (?string $state, Set $set) use ($record): void {
                        $line = self::lineOf($record, $state);
                        $set('description', $line?->description);
                        $set('quantity', $line?->quantity);
                        $set('unit_amount', $line ? Currencies::fromMinor((int) $line->unit_amount, $record->currency) : null);
                        $set('tax_rates', $line?->tax_rate_ids ?? []);
                    }),
                TextInput::make('description')->maxLength(5000),
                TextInput::make('quantity')->numeric()->integer()->minValue(1)
                    ->hidden(fn (Get $get) => self::lineOf($record, $get('line'))?->proration ?? false),
                TextInput::make('unit_amount')->label('Unit amount')->numeric()
                    ->hidden(fn (Get $get) => ($line = self::lineOf($record, $get('line'))) === null || $line->proration || $line->price_id !== null)
                    ->helperText(__('In major units. Lines created from a price keep the price amount.')),
                Select::make('tax_rates')->label('Tax rates')->multiple()->searchable()->preload()
                    ->options(fn () => TaxRate::query()->where('active', true)->limit(100)->pluck('display_name', 'id')->all()),
            ])
            ->action(function (Invoice $record, array $data): void {
                $line = self::lineOf($record, $data['line']);

                BillingActions::run('invoice.line_updated', function () use ($record, $line, $data): InvoiceLineItem {
                    if (! $line) {
                        throw BillingException::missing("No such line item: ':id'", 'line', replace: ['id' => $data['line']]);
                    }

                    $payload = ['description' => (string) ($data['description'] ?? ''), 'tax_rates' => array_values($data['tax_rates'] ?? [])];

                    if (! $line->proration) {
                        $quantity = (int) ($data['quantity'] ?? $line->quantity);
                        $payload['quantity'] = $quantity;

                        if ($line->price_id === null && filled($data['unit_amount'] ?? null)) {
                            $payload['amount'] = Amount::mul(Currencies::toMinor($data['unit_amount'], $record->currency) ?? 0, $quantity);
                        }
                    }

                    return app(InvoiceItemService::class)->updateLine($record, $line->id, $payload);
                }, 'Line updated', $record, self::TOTALS);
            });
    }

    public static function removeLine(): Action
    {
        return Action::make('removeLine')->label('Remove lines')->icon(Heroicon::OutlinedMinusCircle)->color('danger')
            ->modalHeading(__('Remove lines from draft invoice'))
            ->visible(fn (Invoice $record) => self::isDraft($record) && $record->lines()->exists())
            ->schema(fn (Invoice $record) => [
                Select::make('lines')->multiple()->required()->options(self::lineOptions($record)),
                Toggle::make('keep_pending')->label('Keep the one-off items as pending invoice items')->default(false)
                    ->helperText(__('Otherwise the items behind the lines are deleted.')),
            ])
            ->action(fn (Invoice $record, array $data) => BillingActions::run(
                'invoice.line_removed',
                fn () => app(InvoiceItemService::class)->editLines($record, remove: array_fill_keys($data['lines'], ($data['keep_pending'] ?? false) ? 'unassign' : 'delete')),
                'Lines removed', $record, self::TOTALS,
            ));
    }

    public static function deleteDraft(): Action
    {
        return Action::make('deleteDraft')->label('Delete draft')->icon(Heroicon::OutlinedTrash)->color('danger')->requiresConfirmation()
            ->modalDescription(__('The draft is removed and its one-off items go back to pending. Finalized invoices cannot be deleted, only voided.'))
            ->visible(fn (Invoice $record) => self::isDraft($record) && $record->billing_reason === BillingReason::Manual)
            ->action(function (Invoice $record, Action $action): void {
                $ok = BillingActions::run('invoice.deleted', fn () => app(InvoiceService::class)->delete($record), 'Draft invoice deleted');

                if ($ok && $action->getLivewire() instanceof ViewRecord) {
                    $action->redirect(InvoiceResource::getUrl());
                }
            });
    }

    /** @return array<string, string> */
    private static function lineOptions(Invoice $invoice): array
    {
        return $invoice->lines()->orderBy('created_at')->orderBy('id')->get()
            ->mapWithKeys(fn (InvoiceLineItem $l) => [$l->id => ($l->description ?: $l->id).' ('.Currencies::format($l->amount, $invoice->currency).')'])->all();
    }

    private static function lineOf(Invoice $invoice, mixed $id): ?InvoiceLineItem
    {
        return $id ? $invoice->lines()->find($id) : null;
    }
}
