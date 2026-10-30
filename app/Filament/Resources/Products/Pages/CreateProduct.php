<?php

namespace App\Filament\Resources\Products\Pages;

use App\Billing\Exceptions\BillingException;
use App\Filament\Resources\Products\ProductForm;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\ServiceCall;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateProduct extends CreateRecord
{
    protected static string $resource = ProductResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return ProductForm::create($data);
        } catch (BillingException|ValidationException $e) {
            ServiceCall::fail(null, ServiceCall::message($e));
            $this->halt();
        }
    }
}
