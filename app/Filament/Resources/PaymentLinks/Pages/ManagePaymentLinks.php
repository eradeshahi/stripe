<?php

namespace App\Filament\Resources\PaymentLinks\Pages;

use App\Billing\Services\PaymentLinkService;
use App\Filament\Resources\PaymentLinks\PaymentLinkResource;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Gate;

class ManagePaymentLinks extends ManageRecords
{
    protected static string $resource = PaymentLinkResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New payment link')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('billing.write'))
                ->modalHeading(__('Create payment link'))->modalWidth('4xl')
                ->schema([Grid::make(2)->schema(PaymentLinkResource::createForm())])
                ->action(fn (array $data, Action $action) => ServiceCall::run(
                    $action, fn () => app(PaymentLinkService::class)->create(PaymentLinkResource::createPayload($data)), 'Payment link created',
                )),
        ];
    }
}
