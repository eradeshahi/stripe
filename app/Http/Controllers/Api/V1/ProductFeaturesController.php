<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\ProductFeatureService;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductFeatureResource;
use App\Models\Product;
use App\Models\ProductFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductFeaturesController extends Controller
{
    use RejectsUnknownParameters;

    public function __construct(private readonly ProductFeatureService $links) {}

    public function index(Request $request, Product $product): JsonResponse
    {
        $query = ProductFeature::query()->where('product_id', $product->id)->with('feature');

        return response()->json(Page::of($query, $request, ProductFeatureResource::class));
    }

    public function show(Product $product, string $productFeature): ProductFeatureResource
    {
        return new ProductFeatureResource($this->link($product, $productFeature));
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        $this->rejectUnknown($request, ['entitlement_feature']);

        $data = $request->validate(['entitlement_feature' => ['required', 'string', 'max:255']]);

        return (new ProductFeatureResource($this->links->attach($product, $data['entitlement_feature'])))->response()->setStatusCode(200);
    }

    public function destroy(Product $product, string $productFeature): JsonResponse
    {
        $link = $this->link($product, $productFeature);
        $this->links->detach($link);

        return response()->json(['id' => $link->id, 'object' => 'product_feature', 'deleted' => true]);
    }

    private function link(Product $product, string $id): ProductFeature
    {
        return ProductFeature::query()->where('product_id', $product->id)->with('feature')->find($id)
            ?? throw BillingException::missing("No such product feature: ':id'", replace: ['id' => $id]);
    }
}
