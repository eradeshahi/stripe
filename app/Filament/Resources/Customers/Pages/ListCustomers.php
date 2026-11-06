<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CustomerService;
use App\Billing\Support\CustomerSearch;
use App\Filament\Exports\CustomerExporter;
use App\Filament\Resources\Customers\CustomerForm;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\ExportActions;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExportActions::csv(CustomerExporter::class),
            Action::make('create')->label('New customer')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('billing.write'))
                ->modalHeading(__('Create customer'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(CustomerForm::schema(creating: true))])
                ->action(function (array $data, Action $action): void {
                    $customer = ServiceCall::run($action, fn () => app(CustomerService::class)->create(CustomerForm::payload($data)), 'Customer created');

                    $this->redirect(CustomerResource::getUrl('view', ['record' => $customer]));
                }),
        ];
    }

    /** Stripe search syntax (field:'value', field~'part', metadata['k']:'v') is used when the box looks like it. */
    protected function applySearchToTableQuery(Builder $query): Builder
    {
        $search = trim((string) $this->getTableSearch());

        if (preg_match('/^-?(?:[a-z_]+|metadata\[.+\])\s*(?:>=|<=|:|~|>|<)/', $search) !== 1) {
            return parent::applySearchToTableQuery($query);
        }

        try {
            CustomerSearch::apply($query, $search);
        } catch (BillingException) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }
}
