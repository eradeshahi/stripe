<?php

namespace App\Filament\Resources\PromotionCodes\Pages;

use App\Billing\Services\PromotionCodeService;
use App\Filament\Resources\PromotionCodes\PromotionCodeResource;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Gate;

class ManagePromotionCodes extends ManageRecords
{
    protected static string $resource = PromotionCodeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New promotion code')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('billing.write'))
                ->modalHeading(__('Create promotion code'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(PromotionCodeResource::createForm())])
                ->action(fn (array $data, Action $action) => ServiceCall::run(
                    $action, fn () => app(PromotionCodeService::class)->create(PromotionCodeResource::createPayload($data)), 'Promotion code created',
                )),
        ];
    }
}
