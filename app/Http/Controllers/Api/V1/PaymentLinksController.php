<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\PaymentLinkService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentLinkItemResource;
use App\Http\Resources\PaymentLinkResource;
use App\Models\PaymentLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentLinksController extends Controller
{
    use HandlesCatalogRequests;

    private const EXPANDABLE = ['line_items'];

    public function __construct(private readonly PaymentLinkService $links) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $query = PaymentLink::query()->with('items.price.product')
            ->when($request->query('active') !== null, fn ($q) => $q->where('active', $request->boolean('active')));

        return response()->json(Page::of($query, $request, PaymentLinkResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->links->create($this->body($request))));
    }

    public function show(Request $request, PaymentLink $paymentLink): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($paymentLink);
    }

    public function update(Request $request, PaymentLink $paymentLink): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->links->update($paymentLink, $this->body($request))));
    }

    public function lineItems(Request $request, PaymentLink $paymentLink): JsonResponse
    {
        Expand::parse($request, ['price'], list: true);
        $items = $paymentLink->items()->with('price.product')->get();

        return response()->json([
            'object' => 'list',
            'data' => PaymentLinkItemResource::collection($items)->resolve($request),
            'has_more' => false,
            'url' => "/v1/payment_links/{$paymentLink->id}/line_items",
        ]);
    }

    private function respond(PaymentLink $link): JsonResponse
    {
        return PaymentLinkResource::make($link)->response()->setStatusCode(200);
    }
}
