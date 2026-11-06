<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\FeatureService;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\FeatureResource;
use App\Models\Feature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EntitlementFeaturesController extends Controller
{
    use HandlesCatalogRequests, RejectsUnknownParameters;

    public function __construct(private readonly FeatureService $features) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['archived' => ['nullable', 'in:true,false,1,0']]);

        $query = Feature::query()
            ->when($request->filled('archived'), fn ($q) => $q->where('active', ! $request->boolean('archived')))
            ->when(Page::filter($request, 'lookup_key'), fn ($q, $key) => $q->where('lookup_key', $key));

        return response()->json(Page::of($query, $request, FeatureResource::class));
    }

    public function show(Feature $feature): FeatureResource
    {
        return new FeatureResource($feature);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['name', 'lookup_key', 'metadata']);

        return (new FeatureResource($this->features->create($this->body($request))))->response()->setStatusCode(200);
    }

    public function update(Request $request, Feature $feature): FeatureResource
    {
        $this->rejectUnknown($request, ['name', 'active', 'metadata']);

        return new FeatureResource($this->features->update($feature, $this->body($request)));
    }
}
