<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Billing\Services\ProductFeatureService;
use App\Filament\Support\ServiceCall;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductFeature;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class FeaturesRelationManager extends RelationManager
{
    protected static string $relationship = 'productFeatures';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Features');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('feature'))
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                Action::make('attach')->label('Attach feature')->icon('heroicon-o-plus')
                    ->visible(fn () => Gate::allows('billing.write'))
                    ->modalHeading(__('Attach a feature'))
                    ->modalDescription(__('Customers subscribed to a price of this product get access to the feature.'))
                    ->schema([
                        Select::make('feature')->required()->searchable()->options(fn () => $this->attachable()),
                    ])
                    ->action(function (array $data, Action $action): void {
                        /** @var Product $product */
                        $product = $this->getOwnerRecord();

                        ServiceCall::run($action, fn () => app(ProductFeatureService::class)->attach($product, $data['feature']), 'Feature attached');
                    }),
            ])
            ->columns([
                TextColumn::make('feature.name')->label('Feature'),
                TextColumn::make('feature.lookup_key')->label('Lookup key')->copyable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => __($state))->state(fn (ProductFeature $l) => $l->feature->active ? 'Active' : 'Archived')
                    ->color(fn (string $state) => $state === 'Active' ? 'success' : 'gray'),
                TextColumn::make('created_at')->label('Attached')->dateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('detach')->icon('heroicon-o-x-mark')->color('danger')->requiresConfirmation()
                    ->modalDescription(__('Customers lose access unless another subscription still grants the feature.'))
                    ->visible(fn () => Gate::allows('billing.write'))
                    ->action(fn (ProductFeature $record, Action $action) => ServiceCall::run(
                        $action, fn () => app(ProductFeatureService::class)->detach($record), 'Feature detached',
                    )),
            ])
            ->emptyStateHeading(__('No features attached'));
    }

    /** @return array<string, string> */
    private function attachable(): array
    {
        $attached = ProductFeature::query()->where('product_id', $this->getOwnerRecord()->getKey())->pluck('feature_id');

        return Feature::query()->where('active', true)->whereNotIn('id', $attached)->orderBy('name')->get()
            ->mapWithKeys(fn (Feature $f) => [$f->id => "{$f->name} ({$f->lookup_key})"])->all();
    }
}
