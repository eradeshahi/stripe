<?php

namespace App\Filament\Resources\PortalConfigurations\Pages;

use App\Billing\Services\PortalConfigurationService;
use App\Filament\Resources\PortalConfigurations\PortalConfigurationResource;
use App\Filament\Support\ServiceCall;
use App\Models\BillingPortalConfiguration;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class ManagePortalConfigurations extends ManageRecords
{
    protected static string $resource = PortalConfigurationResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Customer portal');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDefault')->label('Set up default configuration')
                ->visible(fn () => Gate::allows('settings.write') && ! BillingPortalConfiguration::query()->exists())
                ->action(function (Action $action): void {
                    Gate::authorize('settings.write');
                    ServiceCall::run($action, fn () => app(PortalConfigurationService::class)->default(), 'Default configuration created');
                }),
            Action::make('createConfiguration')->label('New configuration')
                ->visible(fn () => Gate::allows('settings.write') && BillingPortalConfiguration::query()->exists())
                ->slideOver()->modalWidth('3xl')
                ->schema(PortalConfigurationResource::formFields())
                ->action(function (array $data, Action $action): void {
                    ServiceCall::run($action, fn () => PortalConfigurationResource::save(null, $data), 'Configuration created');
                }),
        ];
    }
}
