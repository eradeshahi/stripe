<?php

namespace App\Filament\Resources\TaxRules\Pages;

use App\Billing\Services\TaxRuleService;
use App\Filament\Resources\TaxRules\TaxRuleResource;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Gate;

class ManageTaxRules extends ManageRecords
{
    protected static string $resource = TaxRuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New tax rule')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('settings.write'))
                ->modalHeading(__('Create tax rule'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(TaxRuleResource::fields())])
                ->action(fn (array $data, Action $action) => ServiceCall::run(
                    $action, fn () => app(TaxRuleService::class)->create(TaxRuleResource::payload($data)), 'Tax rule created',
                )),
        ];
    }
}
