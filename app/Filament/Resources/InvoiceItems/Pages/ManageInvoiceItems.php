<?php

namespace App\Filament\Resources\InvoiceItems\Pages;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\InvoiceItemService;
use App\Filament\Resources\InvoiceItems\InvoiceItemResource;
use App\Filament\Resources\InvoiceItems\InvoiceLineForm;
use App\Filament\Support\BillingActions;
use App\Filament\Support\Currencies;
use App\Models\Customer;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ManageInvoiceItems extends ManageRecords
{
    protected static string $resource = InvoiceItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createInvoiceItem')->label('New invoice item')->icon(Heroicon::OutlinedPlus)
                ->modalHeading(__('Create pending invoice item'))
                ->visible(fn () => BillingActions::canWrite())
                ->schema([
                    Select::make('customer')->searchable()->required()
                        ->getSearchResultsUsing(fn (string $search) => Customer::query()
                            ->where(fn (Builder $q) => $q->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%"))
                            ->limit(50)->get()->mapWithKeys(fn (Customer $c) => [$c->id => $c->email ?? $c->name ?? $c->id])->all())
                        ->getOptionLabelUsing(fn ($value) => ($c = Customer::query()->find($value))?->email ?? $c?->name ?? $value),
                    Select::make('currency')->options(Currencies::options())->searchable()->placeholder(__('Customer or account default')),
                    ...InvoiceLineForm::fields(),
                ])
                ->action(fn (array $data) => BillingActions::run('invoiceitem.created', function () use ($data) {
                    $customer = Customer::query()->find($data['customer']) ?? throw BillingException::missing('No such customer.', 'customer');
                    $currency = strtolower($data['currency'] ?? '') ?: ($customer->currency ?? Currencies::default());
                    $payload = InvoiceLineForm::payload($data, $currency);

                    if (filled($data['currency'] ?? null)) {
                        $payload['currency'] = $currency;
                    }

                    return app(InvoiceItemService::class)->create($customer, $payload);
                }, 'Invoice item created')),
        ];
    }
}
