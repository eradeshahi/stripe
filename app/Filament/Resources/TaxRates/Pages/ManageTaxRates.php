<?php

namespace App\Filament\Resources\TaxRates\Pages;

use App\Billing\Services\TaxRateService;
use App\Filament\Resources\TaxRates\TaxRateResource;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Gate;

class ManageTaxRates extends ManageRecords
{
    protected static string $resource = TaxRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New tax rate')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('billing.write'))
                ->modalHeading(__('Create tax rate'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(TaxRateResource::createForm())])
                ->action(fn (array $data, Action $action) => ServiceCall::run(
                    $action, fn () => app(TaxRateService::class)->create(TaxRateResource::createPayload($data)), 'Tax rate created',
                )),
        ];
    }
}
