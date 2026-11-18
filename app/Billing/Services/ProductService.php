<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Patch;
use App\Http\Resources\ProductResource;
use App\Http\Rules\Metadata;
use App\Models\Price;
use App\Models\Product;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ProductService
{
    private const DEFAULT_PRICE_KEYS = ['currency', 'unit_amount', 'unit_amount_decimal', 'recurring', 'tax_behavior', 'metadata'];

    public function __construct(
        private readonly EventRecorder $events,
        private readonly PriceService $prices,
    ) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): Product
    {
        $data = Validator::make($input, $this->rules() + [
            'id' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,40}$/', fn (string $a, mixed $id, Closure $fail) => $this->ownsProductId($id) && $fail('A product with this id already exists.')],
            'name' => ['required', 'string', 'max:250'],
            'default_price_data' => ['nullable', 'array'],
        ])->validate();

        // The primary key is global: when another tenant already holds the requested id, fall back to a generated one
        // rather than refuse (the generated id still shows the requested one is taken). The same account's other mode is rejected above.
        $id = isset($data['id']) && ! Product::withoutGlobalScopes()->whereKey($data['id'])->exists() ? $data['id'] : null;

        return DB::transaction(function () use ($data, $id): Product {
            $product = Product::create([
                'id' => $id,
                'name' => $data['name'],
                'active' => $data['active'] ?? true,
                'description' => $data['description'] ?? null,
                'images' => $data['images'] ?? [],
                'marketing_features' => $this->features($data['marketing_features'] ?? []),
                'metadata' => Patch::metadata(null, $data['metadata'] ?? []),
                'statement_descriptor' => isset($data['statement_descriptor']) ? strtoupper($data['statement_descriptor']) : null,
                'unit_label' => $data['unit_label'] ?? null,
                'url' => $data['url'] ?? null,
            ]);

            $this->events->record('product.created', $product);

            if (! empty($data['default_price_data'])) {
                $price = $this->prices->create(Arr::only($data['default_price_data'], self::DEFAULT_PRICE_KEYS) + ['product' => $product->id]);

                $product->update(['default_price_id' => $price->id]);
                $this->events->record('product.updated', $product, ['default_price' => null]);
            }

            return $product;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(Product $product, array $input): Product
    {
        $data = Validator::make($input, $this->rules() + [
            'name' => ['sometimes', 'required', 'string', 'max:250'],
            'default_price' => ['nullable', 'string'],
        ])->validate();

        return DB::transaction(function () use ($product, $data): Product {
            $before = (new ProductResource($product))->resolve();

            foreach (['name', 'active', 'description', 'unit_label', 'url'] as $field) {
                if (array_key_exists($field, $data)) {
                    $product->{$field} = $data[$field];
                }
            }

            if (array_key_exists('images', $data)) {
                $product->images = $data['images'] ?? [];
            }

            if (array_key_exists('marketing_features', $data)) {
                $product->marketing_features = $this->features($data['marketing_features'] ?? []);
            }

            if (array_key_exists('metadata', $data)) {
                $product->metadata = Patch::metadata($product->metadata, $data['metadata']);
            }

            if (array_key_exists('statement_descriptor', $data)) {
                $product->statement_descriptor = isset($data['statement_descriptor']) ? strtoupper($data['statement_descriptor']) : null;
            }

            if (array_key_exists('default_price', $data)) {
                $product->default_price_id = $this->defaultPrice($product, $data['default_price']);
            }

            if ($product->isDirty()) {
                $product->save();
                $this->events->record('product.updated', $product, Patch::previous($before, (new ProductResource($product))->resolve()));
            }

            return $product;
        });
    }

    public function delete(Product $product): void
    {
        if ($product->prices()->exists()) {
            throw BillingException::invalid('This product cannot be deleted because it has one or more user-created prices.', 'id');
        }

        DB::transaction(function () use ($product): void {
            $this->events->record('product.deleted', $product);
            $product->delete();
        });
    }

    /** @param  list<array{name: string}>  $features */
    private function features(array $features): array
    {
        return array_map(fn (array $feature) => ['name' => $feature['name']], $features);
    }

    private function defaultPrice(Product $product, ?string $priceId): ?string
    {
        if ($priceId === null || $priceId === '') {
            return null;
        }

        $price = Price::query()->whereKey($priceId)->where('product_id', $product->id)->first();

        if (! $price) {
            throw BillingException::invalid("No such price on this product: ':id'", 'default_price', replace: ['id' => $priceId]);
        }

        if (! $price->active) {
            throw BillingException::invalid('The default price must be an active price.', 'default_price');
        }

        return $price->id;
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'active' => ['boolean'],
            'description' => ['nullable', 'string', 'max:40000'],
            'images' => ['nullable', 'array', 'max:8'],
            'images.*' => ['string', 'url', 'max:2048'],
            'marketing_features' => ['nullable', 'array', 'max:15'],
            'marketing_features.*.name' => ['required', 'string', 'max:80'],
            'metadata' => ['nullable', new Metadata],
            'statement_descriptor' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (strlen($value) > 22 || preg_match('/[<>\\\\"\']/', $value) || ! preg_match('/[A-Za-z]/', $value) || preg_match('/[^\x20-\x7E]/', $value)) {
                    $fail('The statement descriptor must be at most 22 ASCII characters, contain a letter and not include < > \\ " or \'.');
                }
            }],
            'unit_label' => ['nullable', 'string', 'max:12'],
            'url' => ['nullable', 'string', 'url', 'max:2048'],
        ];
    }

    /** Taken in either mode of this account (both modes belong to the same merchant, so nothing leaks). */
    private function ownsProductId(mixed $id): bool
    {
        return Product::withoutGlobalScopes()->whereKey($id)->where('account_id', app(BillingContext::class)->accountId())->exists();
    }
}
