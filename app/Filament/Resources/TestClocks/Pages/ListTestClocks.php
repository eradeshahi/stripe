<?php

namespace App\Filament\Resources\TestClocks\Pages;

use App\Filament\Resources\TestClocks\TestClockResource;
use Filament\Resources\Pages\ListRecords;

class ListTestClocks extends ListRecords
{
    protected static string $resource = TestClockResource::class;

    protected function getHeaderActions(): array
    {
        return [TestClockResource::createAction()];
    }
}
