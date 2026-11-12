<?php

namespace App\Filament\Resources\TaxRules;

use App\Billing\Services\TaxRateService;
use App\Billing\Services\TaxRuleService;
use App\Billing\Support\Countries;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\TaxRules\Pages\ManageTaxRules;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Models\TaxRule;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** What automatic tax charges per country (or state). Only takes effect where a tax registration is active. */
class TaxRuleResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = TaxRule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::SETTINGS;

    protected static ?int $navigationSort = 71;

    protected static ?string $navigationLabel = 'Tax rules';

    protected static ?string $recordTitleAttribute = 'display_name';

    protected static ?string $modelLabel = 'tax rule';

    protected static function writeAbility(): string
    {
        return 'settings.write';
    }

    /** @return list<mixed> */
    public static function fields(): array
    {
        return [
            Select::make('country')->label('Country (ISO code)')->required()->options(fn () => Countries::names())->searchable(),
            TextInput::make('state')->maxLength(10)->helperText(__('Leave empty for a country-wide rule.')),
            TextInput::make('display_name')->label('Name on invoices')->required()->maxLength(50)->placeholder('VAT'),
            TextInput::make('percentage')->required()->numeric()->minValue(0)->maxValue(100)->rules(['regex:/^\d{1,3}(\.\d{1,4})?$/'])->suffix('%'),
            Select::make('tax_type')->options(collect(TaxRateService::TAX_TYPES)->mapWithKeys(fn ($t) => [$t => str_replace('_', ' ', $t)])->all())->searchable(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function payload(array $data): array
    {
        return array_filter($data, fn ($v) => $v !== null && $v !== '');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('country')
            ->columns([
                TextColumn::make('country')->badge()->searchable()->sortable(),
                TextColumn::make('state')->placeholder('All')->searchable(),
                TextColumn::make('display_name')->label('Name')->searchable(),
                TextColumn::make('percentage')->suffix('%')->state(fn (TaxRule $r) => rtrim(rtrim((string) $r->percentage, '0'), '.')),
                TextColumn::make('tax_type')->placeholder('-')->toggleable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (TaxRule $r) => $r->active ? 'Active' : 'Inactive')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Status')->trueLabel(__('Active'))->falseLabel(__('Inactive')),
            ])
            ->recordActions([
                Action::make('edit')->icon('heroicon-o-pencil-square')->visible(fn () => Gate::allows('settings.write'))
                    ->modalHeading(__('Edit tax rule'))
                    ->schema(self::fields())
                    ->fillForm(fn (TaxRule $record) => $record->only(['country', 'state', 'display_name', 'tax_type']) + ['percentage' => rtrim(rtrim((string) $record->percentage, '0'), '.')])
                    ->action(fn (array $data, TaxRule $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(TaxRuleService::class)->update($record, ['state' => null, 'tax_type' => null, ...self::payload($data)]), 'Tax rule updated',
                    )),

                Action::make('toggle')->label(fn (TaxRule $record) => $record->active ? __('Deactivate') : __('Activate'))
                    ->icon('heroicon-o-power')->color('gray')->visible(fn () => Gate::allows('settings.write'))
                    ->action(fn (TaxRule $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(TaxRuleService::class)->update($record, ['active' => ! $record->active]), 'Tax rule updated',
                    )),

                Action::make('delete')->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                    ->modalDescription(__('Invoices already finalized keep the tax they were charged.'))
                    ->visible(fn () => Gate::allows('settings.write'))
                    ->action(function (TaxRule $record): void {
                        $record->delete();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageTaxRules::route('/')];
    }
}
