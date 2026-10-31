<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Exports\PaymentExporter;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Support\ExportActions;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [ExportActions::csv(PaymentExporter::class)];
    }
}
