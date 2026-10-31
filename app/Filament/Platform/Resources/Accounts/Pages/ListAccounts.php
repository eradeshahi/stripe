<?php

namespace App\Filament\Platform\Resources\Accounts\Pages;

use App\Filament\Platform\Resources\Accounts\AccountResource;
use Filament\Resources\Pages\ListRecords;

class ListAccounts extends ListRecords
{
    protected static string $resource = AccountResource::class;
}
