<?php

namespace App\Filament\Resources\TaxRates;

use App\Billing\Services\TaxRateService;
use App\Billing\Support\Countries;
use App\Billing\Support\Locale;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\TaxRates\Pages\ManageTaxRates;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Http\Rules\Metadata;
use App\Models\TaxRate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class TaxRateResource extends Resource
{
    use AuthorizesByRole, TranslatesResourceLabels;

    protected static ?string $model = TaxRate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::CATALOG;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Tax rates';

    protected static ?string $recordTitleAttribute = 'display_name';

    /** @return list<mixed> */
    public static function createForm(): array
    {
        return [
            TextInput::make('display_name')->required()->maxLength(50)->helperText(__('Shown to customers on invoices.')),
            TextInput::make('percentage')->required()->numeric()->minValue(0)->maxValue(100)
                ->rules(['regex:/^\d{1,3}(\.\d{1,4})?$/'])->suffix('%')->helperText(__('Cannot be changed later.')),
            Toggle::make('inclusive')->label('Inclusive (already part of the price)')->default(false)->inline(false)->helperText(__('Cannot be changed later.')),
            TextInput::make('jurisdiction')->maxLength(50),
            Select::make('country')->label('Country (ISO code)')->options(fn () => Countries::names())->searchable(),
            TextInput::make('state')->maxLength(10),
            Select::make('tax_type')->options(collect(TaxRateService::TAX_TYPES)->mapWithKeys(fn ($t) => [$t => Locale::value($t, true)])->all())->searchable(),
            Textarea::make('description')->maxLength(5000)->columnSpanFull(),
            KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true))->columnSpanFull(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function createPayload(array $data): array
    {
        $input = array_filter($data, fn ($v) => $v !== null && $v !== '' && $v !== []);
        $input['inclusive'] = (bool) ($data['inclusive'] ?? false);

        return $input;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('display_name')->searchable(),
                TextColumn::make('percentage')->suffix('%')->state(fn (TaxRate $r) => rtrim(rtrim((string) $r->percentage, '0'), '.')),
                TextColumn::make('type')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (TaxRate $r) => $r->inclusive ? 'Inclusive' : 'Exclusive')->color('gray'),
                TextColumn::make('jurisdiction')->placeholder('-')->searchable(),
                TextColumn::make('region')->state(fn (TaxRate $r) => collect([$r->country, $r->state])->filter()->implode(' / '))->placeholder('-'),
                TextColumn::make('tax_type')->placeholder('-')->toggleable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))->state(fn (TaxRate $r) => $r->active ? 'Active' : 'Archived')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Status')->trueLabel(__('Active'))->falseLabel(__('Archived'))->default(true),
            ])
            ->recordActions([
                Action::make('edit')->icon('heroicon-o-pencil-square')->visible(fn () => Gate::allows('billing.write'))
                    ->modalHeading(__('Edit tax rate'))
                    ->modalDescription(__('Percentage and inclusive/exclusive are fixed once created.'))
                    ->schema([
                        TextInput::make('display_name')->required()->maxLength(50),
                        TextInput::make('jurisdiction')->maxLength(50),
                        Textarea::make('description')->maxLength(5000),
                        KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true)),
                    ])
                    ->fillForm(fn (TaxRate $record) => $record->only(['display_name', 'jurisdiction', 'description']) + ['metadata' => $record->metadata ?? []])
                    ->action(function (array $data, TaxRate $record, Action $action): void {
                        ServiceCall::run($action, fn () => app(TaxRateService::class)->update($record, [
                            'display_name' => $data['display_name'],
                            'jurisdiction' => ($data['jurisdiction'] ?? '') === '' ? null : $data['jurisdiction'],
                            'description' => ($data['description'] ?? '') === '' ? null : $data['description'],
                            'metadata' => array_replace(array_fill_keys(array_keys($record->metadata ?? []), ''), $data['metadata'] ?? []),
                        ]), 'Tax rate updated');
                    }),

                Action::make('archive')->icon('heroicon-o-archive-box')->color('gray')->requiresConfirmation()
                    ->modalDescription(__('Archived tax rates cannot be attached to anything new. Existing invoices and subscriptions keep using them.'))
                    ->visible(fn (TaxRate $record) => Gate::allows('billing.write') && $record->active)
                    ->action(fn (TaxRate $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(TaxRateService::class)->update($record, ['active' => false]), 'Tax rate archived',
                    )),

                Action::make('unarchive')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->visible(fn (TaxRate $record) => Gate::allows('billing.write') && ! $record->active)
                    ->action(fn (TaxRate $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(TaxRateService::class)->update($record, ['active' => true]), 'Tax rate restored',
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageTaxRates::route('/')];
    }
}
