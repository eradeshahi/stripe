<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\ProductService;
use App\Billing\Support\CatalogSearch;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductsController extends Controller
{
    use HandlesCatalogRequests, RejectsUnknownParameters;

    private const FIELDS = [
        'name', 'active', 'description', 'images', 'marketing_features', 'metadata', 'statement_descriptor', 'unit_label', 'url',
    ];

    private const IGNORED = ['tax_code', 'tax_details', 'shippable', 'package_dimensions'];

    private const EXPANDABLE = ['default_price'];

    public function __construct(private readonly ProductService $products) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $query = Product::query()
            ->with(array_intersect(Expand::relations($request), ['defaultPrice']))
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->when($request->query('ids'), fn ($q, $ids) => $q->whereKey(array_slice((array) $ids, 0, 100)))
            ->when($request->query('url'), fn ($q, $url) => $q->where('url', $url));

        return response()->json(Page::of($query, $request, ProductResource::class, byCreated: true));
    }

    public function search(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        $query = Product::query()->with(array_intersect(Expand::relations($request), ['defaultPrice']));

        return response()->json(CatalogSearch::result($query, $request, ProductResource::class, 'product'));
    }

    public function show(Request $request, Product $product): ProductResource
    {
        Expand::parse($request, self::EXPANDABLE);

        return new ProductResource($product);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, [...self::FIELDS, 'id', 'default_price_data'], self::IGNORED);

        $product = $this->mutate($request, self::EXPANDABLE, fn () => $this->products->create($this->body($request)));

        return (new ProductResource($product))->response()->setStatusCode(200);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $this->rejectUnknown($request, [...self::FIELDS, 'default_price'], self::IGNORED);

        $product = $this->mutate($request, self::EXPANDABLE, fn () => $this->products->update($product, $this->body($request)));

        return (new ProductResource($product))->response()->setStatusCode(200);
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->products->delete($product);

        return response()->json(['id' => $product->id, 'object' => 'product', 'deleted' => true]);
    }
}
