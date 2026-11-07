<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CouponService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\CouponResource;
use App\Models\Coupon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CouponsController extends Controller
{
    public function __construct(private readonly CouponService $coupons) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, ['applies_to'], list: true);

        foreach (['starting_after', 'ending_before'] as $cursor) {
            if (is_string($public = $request->query($cursor)) && $public !== '') {
                $request->query->set($cursor, Coupon::withTrashed()->where('public_id', $public)->value('id')
                    ?? throw BillingException::invalid('Invalid :cursor.', $cursor, replace: ['cursor' => $cursor]));
            }
        }

        return response()->json(Page::of(Coupon::query(), $request, CouponResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        Expand::parse($request, ['applies_to']);

        return CouponResource::make($this->coupons->create($request->all()))->response()->setStatusCode(200);
    }

    public function show(Request $request, string $coupon): CouponResource
    {
        Expand::parse($request, ['applies_to']);

        return CouponResource::make($this->find($coupon, withTrashed: true));
    }

    public function update(Request $request, string $coupon): CouponResource
    {
        Expand::parse($request, ['applies_to']);

        return CouponResource::make($this->coupons->update($this->find($coupon), $request->all()));
    }

    public function destroy(string $coupon): JsonResponse
    {
        return CouponResource::make($this->coupons->delete($this->find($coupon)))->response();
    }

    private function find(string $id, bool $withTrashed = false): Coupon
    {
        return Coupon::findPublic($id, $withTrashed) ?? throw BillingException::missing("No such coupon: ':id'", replace: ['id' => $id]);
    }
}
