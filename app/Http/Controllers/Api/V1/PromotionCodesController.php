<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\PromotionCodeService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\PromotionCodeResource;
use App\Models\Coupon;
use App\Models\PromotionCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PromotionCodesController extends Controller
{
    private const EXPAND = ['customer', 'promotion.coupon'];

    public function __construct(private readonly PromotionCodeService $codes) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPAND, list: true);

        $query = PromotionCode::query()->with('coupon')
            ->when($request->query('active') !== null, fn ($q) => $q->active($request->boolean('active')))
            ->when(Page::filter($request, 'code'), fn ($q, $code) => $q->where('code_normalized', strtolower($code)))
            ->when(Page::filter($request, 'coupon'), fn ($q, $coupon) => $q->where('coupon_id', Coupon::withTrashed()->where('public_id', $coupon)->value('id') ?? '-'))
            ->when(Page::filter($request, 'customer'), fn ($q, $customer) => $q->where('customer_id', $customer));

        return response()->json(Page::of($query, $request, PromotionCodeResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPAND);

        return PromotionCodeResource::make($this->codes->create($request->all()))->response()->setStatusCode(200);
    }

    public function show(Request $request, string $promotionCode): PromotionCodeResource
    {
        Expand::parse($request, self::EXPAND);

        return PromotionCodeResource::make($this->find($promotionCode));
    }

    public function update(Request $request, string $promotionCode): PromotionCodeResource
    {
        Expand::parse($request, self::EXPAND);

        return PromotionCodeResource::make($this->codes->update($this->find($promotionCode), $request->all()));
    }

    private function find(string $id): PromotionCode
    {
        return PromotionCode::query()->with('coupon')->findOrFail($id);
    }
}
