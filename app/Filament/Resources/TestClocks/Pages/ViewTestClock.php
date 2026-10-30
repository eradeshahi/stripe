<?php

namespace App\Filament\Resources\TestClocks\Pages;

use App\Filament\Resources\TestClocks\TestClockResource;
use Filament\Resources\Pages\ViewRecord;

class ViewTestClock extends ViewRecord
{
    protected static string $resource = TestClockResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TestClockResource::advanceAction()->after(fn () => $this->record->refresh()),
            TestClockResource::deleteAction(),
        ];
    }
}
