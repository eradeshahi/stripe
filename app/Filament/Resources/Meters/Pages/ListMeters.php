<?php

namespace App\Filament\Resources\Meters\Pages;

use App\Billing\Services\BillingMeterService;
use App\Filament\Resources\Meters\MeterResource;
use App\Models\BillingMeter;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListMeters extends ListRecords
{
    protected static string $resource = MeterResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createMeter')->label('Create meter')
                ->visible(fn () => Gate::allows('billing.write'))
                ->schema([
                    TextInput::make('display_name')->required()->maxLength(250),
                    TextInput::make('event_name')->required()->maxLength(100)->regex('/^[A-Za-z0-9_.\-]+$/')
                        ->helperText(__('Sent as event_name in meter events.')),
                    Select::make('aggregation')->required()->default('sum')
                        ->options(['sum' => __('Sum of values'), 'count' => __('Count of events'), 'last' => __('Last value')]),
                    TextInput::make('customer_key')->label('Customer key in payload')->default('stripe_customer_id')->required()->maxLength(100),
                    TextInput::make('value_key')->label('Value key in payload')->default('value')->required()->maxLength(100),
                    Select::make('event_time_window')->placeholder(__('None'))->options(['hour' => __('Hour'), 'day' => __('Day')]),
                ])
                ->action(fn (array $data) => MeterResource::mutate('created', null, 'Meter created', fn (BillingMeterService $s): BillingMeter => $s->create([
                    'display_name' => $data['display_name'],
                    'event_name' => $data['event_name'],
                    'default_aggregation' => ['formula' => $data['aggregation']],
                    'customer_mapping' => ['type' => 'by_id', 'event_payload_key' => $data['customer_key']],
                    'value_settings' => ['event_payload_key' => $data['value_key']],
                    'event_time_window' => $data['event_time_window'] ?? null,
                ]))),
        ];
    }
}
