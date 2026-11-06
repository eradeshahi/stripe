<?php

namespace App\Filament\Resources\Coupons\Pages;

use App\Billing\Services\CouponService;
use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Facades\Gate;

class ManageCoupons extends ManageRecords
{
    protected static string $resource = CouponResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New coupon')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('billing.write'))
                ->modalHeading(__('Create coupon'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(CouponResource::createForm())])
                ->action(fn (array $data, Action $action) => ServiceCall::run(
                    $action, fn () => app(CouponService::class)->create(CouponResource::createPayload($data)), 'Coupon created',
                )),
        ];
    }
}
