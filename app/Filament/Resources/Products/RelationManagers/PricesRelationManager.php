<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Billing\Services\AuditLogger;
use App\Billing\Services\PriceService;
use App\Billing\Services\ProductService;
use App\Billing\Support\Locale;
use App\Filament\Resources\Products\PriceForm;
use App\Filament\Support\ServiceCall;
use App\Models\Price;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class PricesRelationManager extends RelationManager
{
    protected static string $relationship = 'prices';

    public function table(Table $table): Table
    {
        $write = fn () => Gate::allows('billing.write');

        return $table
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                Action::make('addPrice')->label('Add price')->icon('heroicon-o-plus')->visible($write)
                    ->modalHeading(__('Add a price'))->modalWidth('3xl')
                    ->schema([Grid::make(2)->schema(PriceForm::schema())])
                    ->action(function (array $data, Action $action): void {
                        /** @var Product $product */
                        $product = $this->getOwnerRecord();

                        ServiceCall::run($action, function () use ($product, $data): void {
                            $price = app(PriceService::class)->create(['product' => $product->id] + PriceForm::payload($data));

                            if ($product->default_price_id === null) {
                                app(ProductService::class)->update($product, ['default_price' => $price->id]);
                            }
                        }, 'Price added');
                    }),
            ])
            ->columns([
                TextColumn::make('description')->label('Price')->state(fn (Price $p) => PriceForm::describe($p)),
                TextColumn::make('nickname')->placeholder('-')->searchable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn ($state) => Locale::value($state))
                    ->state(fn (Price $p) => $p->id === $this->getOwnerRecord()->default_price_id ? 'Default' : ($p->active ? 'Active' : 'Archived'))
                    ->color(fn (string $state) => match ($state) {
                        'Default' => 'primary', 'Active' => 'success', default => 'gray',
                    }),
                TextColumn::make('lookup_key')->placeholder('-')->toggleable(),
                TextColumn::make('id')->label('ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->localDateTime()->sortable(),
            ])
            ->recordActions([
                Action::make('edit')->icon('heroicon-o-pencil-square')->visible($write)
                    ->modalHeading(__('Edit price'))
                    ->schema(fn (Price $record) => [
                        TextInput::make('nickname')->maxLength(250),
                        TextInput::make('lookup_key')->maxLength(200),
                        Select::make('tax_behavior')->options(['unspecified' => __('Unspecified'), 'exclusive' => __('Exclusive'), 'inclusive' => __('Inclusive')])
                            ->disabled(($record->tax_behavior ?? 'unspecified') !== 'unspecified')->dehydrated(),
                    ])
                    ->fillForm(fn (Price $record) => [
                        'nickname' => $record->nickname, 'lookup_key' => $record->lookup_key, 'tax_behavior' => $record->tax_behavior ?? 'unspecified',
                    ])
                    ->action(function (array $data, Price $record, Action $action): void {
                        ServiceCall::run($action, fn () => app(PriceService::class)->update($record, [
                            'nickname' => ($data['nickname'] ?? '') === '' ? null : $data['nickname'],
                            'lookup_key' => ($data['lookup_key'] ?? '') === '' ? null : $data['lookup_key'],
                            'tax_behavior' => $data['tax_behavior'],
                        ]), 'Price updated');
                    }),

                Action::make('makeDefault')->label('Make default')->icon('heroicon-o-star')->color('gray')
                    ->visible(fn (Price $record) => Gate::allows('billing.write') && $record->active && $record->id !== $this->getOwnerRecord()->default_price_id)
                    ->action(function (Price $record, Action $action): void {
                        ServiceCall::run($action, fn () => app(ProductService::class)->update($this->getOwnerRecord(), ['default_price' => $record->id]), 'Default price changed');
                        $this->getOwnerRecord()->refresh();
                    }),

                Action::make('archive')->icon('heroicon-o-archive-box')->color('gray')->requiresConfirmation()
                    ->modalDescription(__('Archived prices cannot be added to new subscriptions. Existing subscriptions keep billing.'))
                    ->visible(fn (Price $record) => Gate::allows('billing.write') && $record->active)
                    ->action(fn (Price $record, Action $action) => $this->setActive($record, $action, false)),

                Action::make('unarchive')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                    ->visible(fn (Price $record) => Gate::allows('billing.write') && ! $record->active)
                    ->action(fn (Price $record, Action $action) => $this->setActive($record, $action, true)),
            ]);
    }

    private function setActive(Price $record, Action $action, bool $active): void
    {
        ServiceCall::run($action, fn () => app(PriceService::class)->update($record, ['active' => $active]), $active ? __('Price restored') : __('Price archived'));
        app(AuditLogger::class)->record($active ? 'price.unarchived' : 'price.archived', $record);
    }
}
