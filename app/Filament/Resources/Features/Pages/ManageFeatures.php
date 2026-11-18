<?php

namespace App\Filament\Resources\Features\Pages;

use App\Billing\Services\FeatureService;
use App\Filament\Resources\Features\FeatureResource;
use App\Filament\Support\ServiceCall;
use App\Http\Rules\Metadata;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Gate;

class ManageFeatures extends ManageRecords
{
    protected static string $resource = FeatureResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('New feature')->icon('heroicon-o-plus')
                ->visible(fn () => Gate::allows('billing.write'))
                ->modalHeading(__('Create feature'))
                ->schema([
                    TextInput::make('name')->required()->maxLength(80)->helperText(__('Shown in the dashboard.')),
                    TextInput::make('lookup_key')->required()->maxLength(80)->helperText(__('Your code checks this key. Cannot be changed later.')),
                    KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true)),
                ])
                ->action(fn (array $data, Action $action) => ServiceCall::run($action, fn () => app(FeatureService::class)->create([
                    'name' => $data['name'],
                    'lookup_key' => $data['lookup_key'],
                    'metadata' => $data['metadata'] ?? [],
                ]), 'Feature created')),
        ];
    }
}
