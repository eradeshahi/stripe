<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActiveEntitlementResource;
use App\Models\ActiveEntitlement;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActiveEntitlementsController extends Controller
{
    private const EXPANDABLE = ['feature'];

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $id = $request->query('customer');

        if (! is_string($id) || $id === '') {
            throw new BillingException('Missing required param: customer.', param: 'customer', errorCode: 'parameter_missing');
        }

        $customer = Customer::query()->find($id)
            ?? throw new BillingException("No such customer: ':id'", param: 'customer', errorCode: 'resource_missing', replace: ['id' => $id]);

        $query = ActiveEntitlement::query()->where('customer_id', $customer->id)->with('feature');

        return response()->json(Page::of($query, $request, ActiveEntitlementResource::class));
    }

    public function show(Request $request, ActiveEntitlement $activeEntitlement): ActiveEntitlementResource
    {
        Expand::parse($request, self::EXPANDABLE);

        return new ActiveEntitlementResource($activeEntitlement->load('feature'));
    }
}
