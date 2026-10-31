<?php

namespace App\Filament\Resources\PricingTables\Pages;

use App\Filament\Resources\PricingTables\PricingTableResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPricingTables extends ListRecords
{
    protected static string $resource = PricingTableResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New pricing table')];
    }
}
