<?php

namespace App\Filament\Resources\Products\Pages;

use App\Billing\Services\AuditLogger;
use App\Billing\Services\ProductService;
use App\Filament\Resources\Products\ProductForm;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\ServiceCall;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class ViewProduct extends ViewRecord
{
    protected static string $resource = ProductResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->record->name;
    }

    protected function getHeaderActions(): array
    {
        $write = fn () => Gate::allows('billing.write');

        return [
            Action::make('edit')->icon('heroicon-o-pencil-square')->visible($write)
                ->modalHeading(__('Edit product'))->modalWidth('3xl')
                ->schema([Grid::make(2)->schema(ProductForm::schema())])
                ->fillForm(fn (Product $record) => ProductForm::fill($record))
                ->action(function (array $data, Product $record, Action $action): void {
                    ServiceCall::run($action, fn () => app(ProductService::class)->update($record, ProductForm::payload($data, $record)), 'Product updated');
                    $this->record->refresh();
                }),

            Action::make('archive')->icon('heroicon-o-archive-box')->color('gray')->requiresConfirmation()
                ->modalDescription(__('Archived products cannot be added to new subscriptions. Existing subscriptions keep billing.'))
                ->visible(fn () => Gate::allows('billing.write') && $this->record->active)
                ->action(fn (Product $record, Action $action) => $this->setActive($record, $action, false)),

            Action::make('unarchive')->icon('heroicon-o-arrow-uturn-left')->color('gray')
                ->visible(fn () => Gate::allows('billing.write') && ! $this->record->active)
                ->action(fn (Product $record, Action $action) => $this->setActive($record, $action, true)),

            Action::make('delete')->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                ->visible(fn () => Gate::allows('billing.write') && ! $this->record->prices()->exists())
                ->action(function (Product $record, Action $action): void {
                    ServiceCall::run($action, fn () => app(ProductService::class)->delete($record), 'Product deleted');

                    $this->redirect(ProductResource::getUrl());
                }),
        ];
    }

    private function setActive(Product $record, Action $action, bool $active): void
    {
        ServiceCall::run($action, fn () => app(ProductService::class)->update($record, ['active' => $active]), $active ? __('Product restored') : __('Product archived'));
        app(AuditLogger::class)->record($active ? 'product.unarchived' : 'product.archived', $record);
        $this->record->refresh();
    }
}
