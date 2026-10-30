<?php

namespace App\Filament\Resources\CheckoutSessions\Pages;

use App\Filament\Resources\CheckoutSessions\CheckoutSessionResource;
use Filament\Resources\Pages\ManageRecords;

class ManageCheckoutSessions extends ManageRecords
{
    protected static string $resource = CheckoutSessionResource::class;
}
