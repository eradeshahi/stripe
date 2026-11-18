<?php

namespace App\Filament\Resources\Products;

use App\Billing\Services\PriceService;
use App\Billing\Services\ProductService;
use App\Http\Rules\Metadata;
use App\Models\Product;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\DB;

final class ProductForm
{
    /** @return list<mixed> */
    public static function schema(bool $creating = false): array
    {
        $fields = [
            TextInput::make('name')->required()->maxLength(250),
            TextInput::make('unit_label')->maxLength(12)->helperText(__('Shown next to quantities, e.g. "seat".')),
            Textarea::make('description')->maxLength(40000)->columnSpanFull(),
            TextInput::make('statement_descriptor')->maxLength(22),
            TextInput::make('url')->url()->maxLength(2048),
            KeyValue::make('metadata')->rule(new Metadata(keyValueRows: true))->columnSpanFull(),
        ];

        if ($creating) {
            $fields[] = Repeater::make('prices')->columnSpanFull()->addActionLabel(__('Add another price'))
                ->default([[]])->itemLabel(fn (array $state) => $state['nickname'] ?? null)
                ->helperText(__('The first price becomes the default price of the product.'))
                ->columns(2)->schema(PriceForm::schema());
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    public static function fill(Product $product): array
    {
        return $product->only(['name', 'unit_label', 'description', 'statement_descriptor', 'url']) + ['metadata' => $product->metadata ?? []];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function payload(array $data, ?Product $product = null): array
    {
        $input = [];

        foreach (['name', 'unit_label', 'description', 'statement_descriptor', 'url'] as $field) {
            if (array_key_exists($field, $data)) {
                $input[$field] = ($data[$field] ?? '') === '' ? null : $data[$field];
            }
        }

        $input['metadata'] = array_replace(array_fill_keys(array_keys($product?->metadata ?? []), ''), $data['metadata'] ?? []);

        return $input;
    }

    /** @param  array<string, mixed>  $data */
    public static function create(array $data): Product
    {
        return DB::transaction(function () use ($data): Product {
            $products = app(ProductService::class);
            $prices = app(PriceService::class);

            $product = $products->create(self::payload($data));
            $default = null;

            foreach ($data['prices'] ?? [] as $row) {
                $price = $prices->create(['product' => $product->id] + PriceForm::payload($row));
                $default ??= $price;
            }

            return $default ? $products->update($product, ['default_price' => $default->id]) : $product;
        });
    }
}
