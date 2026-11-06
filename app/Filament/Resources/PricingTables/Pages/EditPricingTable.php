<?php

namespace App\Filament\Resources\PricingTables\Pages;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PricingTableService;
use App\Filament\Resources\PricingTables\PricingTableResource;
use App\Filament\Support\ServiceCall;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditPricingTable extends EditRecord
{
    protected static string $resource = PricingTableResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return PricingTableResource::fill($this->record);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(PricingTableService::class)->update($record, PricingTableResource::payload($data));
        } catch (BillingException|ValidationException $e) {
            ServiceCall::fail(null, ServiceCall::message($e));
            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return PricingTableResource::getUrl('view', ['record' => $this->record]);
    }
}
