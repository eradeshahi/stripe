<?php

namespace App\Filament\Resources\Features;

use App\Billing\Services\FeatureService;
use App\Filament\Concerns\AuthorizesByRole;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Features\Pages\ManageFeatures;
use App\Filament\Support\NavGroups;
use App\Filament\Support\ServiceCall;
use App\Http\Rules\Metadata;
use App\Models\Feature;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class FeatureResource extends Resource
{
    use AuthorizesByRole;
    use TranslatesResourceLabels;

    protected static ?string $model = Feature::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|UnitEnum|null $navigationGroup = NavGroups::CATALOG;

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'name';

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->withCount(['productFeatures', 'activeEntitlements']))
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('lookup_key')->searchable()->copyable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (Feature $f) => $f->active ? 'Active' : 'Archived')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('product_features_count')->label('Products')->sortable(),
                TextColumn::make('active_entitlements_count')->label('Customers with access')->sortable(),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('active')->label('Status')->trueLabel(__('Active'))->falseLabel(__('Archived'))->default(true),
            ])
            ->recordActions([
                Action::make('edit')->icon('heroicon-o-pencil-square')->visible(fn () => Gate::allows('billing.write'))
                    ->modalHeading(__('Edit feature'))
                    ->modalDescription(__('The lookup key is fixed once the feature is created.'))
                    ->schema([
                        TextInput::make('name')->required()->maxLength(80),
                        KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true)),
                    ])
                    ->fillForm(fn (Feature $record) => ['name' => $record->name, 'metadata' => $record->metadata ?? []])
                    ->action(function (array $data, Feature $record, Action $action): void {
                        ServiceCall::run($action, fn () => app(FeatureService::class)->update($record, [
                            'name' => $data['name'],
                            'metadata' => array_replace(array_fill_keys(array_keys($record->metadata ?? []), ''), $data['metadata'] ?? []),
                        ]), 'Feature updated');
                    }),

                Action::make('archive')->icon('heroicon-o-archive-box')->color('gray')->requiresConfirmation()
                    ->modalDescription(__('Archived features cannot be attached to products, and customers lose access to them right away.'))
                    ->visible(fn (Feature $record) => Gate::allows('billing.write') && $record->active)
                    ->action(fn (Feature $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(FeatureService::class)->update($record, ['active' => false]), 'Feature archived',
                    )),

                Action::make('unarchive')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->visible(fn (Feature $record) => Gate::allows('billing.write') && ! $record->active)
                    ->action(fn (Feature $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(FeatureService::class)->update($record, ['active' => true]), 'Feature restored',
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageFeatures::route('/')];
    }
}
