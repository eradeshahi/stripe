<?php

namespace App\Filament\Resources\RequestLogs\Pages;

use App\Filament\Resources\RequestLogs\RequestLogResource;
use Filament\Resources\Pages\ManageRecords;

class ManageRequestLogs extends ManageRecords
{
    protected static string $resource = RequestLogResource::class;
}
