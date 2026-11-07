<?php

namespace App\Filament\Resources\TaxRegistrations\Pages;

use App\Billing\Services\TaxRegistrationService;
use App\Billing\Support\Countries;
use App\Filament\Resources\TaxRegistrations\TaxRegistrationResource;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Gate;

class ManageTaxRegistrations extends ManageRecords
{
    protected static string $resource = TaxRegistrationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New registration')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('settings.write'))
                ->modalHeading(__('Register to collect tax'))
                ->schema([
                    Select::make('country')->label('Country (ISO code)')->required()->options(fn () => Countries::names())->searchable(),
                    TextInput::make('state')->maxLength(10)->helperText(__('Leave empty to register for the whole country.')),
                    DateTimePicker::make('active_from')->required()->default(now()),
                    DateTimePicker::make('expires_at'),
                ])
                ->action(fn (array $data, Action $action) => ServiceCall::run(
                    $action,
                    fn () => app(TaxRegistrationService::class)->create(array_filter([
                        'country' => $data['country'],
                        'state' => $data['state'] ?? null,
                        'active_from' => strtotime((string) $data['active_from']),
                        'expires_at' => ($data['expires_at'] ?? null) ? strtotime((string) $data['expires_at']) : null,
                    ], fn ($v) => $v !== null && $v !== '')),
                    'Registration created',
                )),
        ];
    }
}
