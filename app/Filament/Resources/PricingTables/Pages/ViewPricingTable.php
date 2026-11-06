<?php

namespace App\Filament\Resources\PricingTables\Pages;

use App\Billing\Services\PricingTableService;
use App\Filament\Resources\PricingTables\PricingTableResource;
use App\Filament\Support\ServiceCall;
use App\Models\PricingTable;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class ViewPricingTable extends ViewRecord
{
    protected static string $resource = PricingTableResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->record->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->icon('heroicon-o-pencil-square')->visible(fn () => Gate::allows('billing.write'))
                ->url(fn () => PricingTableResource::getUrl('edit', ['record' => $this->record])),

            Action::make('delete')->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                ->modalDescription(__('The payment links created for this table are deactivated.'))
                ->visible(fn () => Gate::allows('billing.write'))
                ->action(function (PricingTable $record, Action $action): void {
                    ServiceCall::run($action, fn () => app(PricingTableService::class)->delete($record), 'Pricing table deleted');

                    $this->redirect(PricingTableResource::getUrl());
                }),
        ];
    }
}
