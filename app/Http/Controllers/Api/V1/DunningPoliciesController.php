<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\DunningPolicies;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\DunningPolicyResource;
use App\Models\DunningPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Not in Stripe: collection schedules per customer or subscription instead of one per account. */
class DunningPoliciesController extends Controller
{
    use RejectsUnknownParameters;

    private const FIELDS = [...DunningPolicy::FIELDS, 'name', 'metadata'];

    public function __construct(private readonly DunningPolicies $policies) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(Page::of(DunningPolicy::query(), $request, DunningPolicyResource::class));
    }

    public function show(DunningPolicy $dunningPolicy): DunningPolicyResource
    {
        return new DunningPolicyResource($dunningPolicy);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, self::FIELDS);

        return (new DunningPolicyResource($this->policies->create($request->all())))->response()->setStatusCode(200);
    }

    public function update(Request $request, DunningPolicy $dunningPolicy): JsonResponse
    {
        $this->rejectUnknown($request, self::FIELDS);

        return (new DunningPolicyResource($this->policies->update($dunningPolicy, $request->all())))->response()->setStatusCode(200);
    }

    public function destroy(DunningPolicy $dunningPolicy): JsonResponse
    {
        $this->policies->delete($dunningPolicy);

        return response()->json(['id' => $dunningPolicy->id, 'object' => 'billing.dunning_policy', 'deleted' => true]);
    }
}
