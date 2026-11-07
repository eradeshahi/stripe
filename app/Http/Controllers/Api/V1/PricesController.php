<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PriceService;
use App\Billing\Support\CatalogSearch;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\PriceResource;
use App\Models\Price;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PricesController extends Controller
{
    use HandlesCatalogRequests, RejectsUnknownParameters;

    private const CREATE = [
        'currency', 'product', 'product_data', 'billing_scheme', 'unit_amount', 'unit_amount_decimal', 'tiers_mode', 'tiers',
        'transform_quantity', 'recurring', 'lookup_key', 'transfer_lookup_key', 'nickname', 'tax_behavior', 'metadata', 'active',
        'currency_options',
    ];

    private const UPDATE = ['active', 'metadata', 'nickname', 'lookup_key', 'transfer_lookup_key', 'tax_behavior', 'currency_options'];

    private const IMMUTABLE = [
        'currency', 'unit_amount', 'unit_amount_decimal', 'billing_scheme', 'tiers', 'tiers_mode', 'transform_quantity', 'recurring', 'product',
    ];

    private const IGNORED = ['tax_code', 'custom_unit_amount'];

    private const EXPANDABLE = ['product', 'tiers', 'currency_options'];

    public function __construct(private readonly PriceService $prices) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $keys = $request->query('lookup_keys');

        if ($keys !== null && (! is_array($keys) || count($keys) > 10)) {
            throw BillingException::invalid('lookup_keys accepts at most 10 keys.', 'lookup_keys');
        }

        $recurring = (array) $request->query('recurring', []);

        $query = Price::query()
            ->with(array_intersect(Expand::relations($request), ['product']))
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->when(Page::filter($request, 'currency'), fn ($q, $currency) => $q->where('currency', strtolower($currency)))
            ->when(Page::filter($request, 'product'), fn ($q, $product) => $q->where('product_id', $product))
            ->when(Page::filter($request, 'type'), fn ($q, $type) => $q->where('type', $type))
            ->when($keys, fn ($q) => $q->whereIn('lookup_key', $keys))
            ->when($recurring['interval'] ?? null, fn ($q, $interval) => $q->where('recurring_interval', $interval))
            ->when($recurring['usage_type'] ?? null, fn ($q, $usage) => $q->where('usage_type', $usage));

        return response()->json(Page::of($query, $request, PriceResource::class));
    }

    public function search(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        $query = Price::query()->with(array_intersect(Expand::relations($request), ['product']));

        return response()->json(CatalogSearch::result($query, $request, PriceResource::class, 'price'));
    }

    public function show(Request $request, Price $price): PriceResource
    {
        Expand::parse($request, self::EXPANDABLE);

        return new PriceResource($price);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, self::CREATE, self::IGNORED);

        $price = $this->mutate($request, self::EXPANDABLE, fn () => $this->prices->create($this->body($request)));

        return (new PriceResource($price))->response()->setStatusCode(200);
    }

    public function update(Request $request, Price $price): JsonResponse
    {
        foreach (self::IMMUTABLE as $field) {
            if ($request->has($field)) {
                throw new BillingException(
                    'Received unknown parameter: :field. Prices are immutable; create a new price and archive this one.',
                    param: $field,
                    errorCode: 'parameter_unknown',
                    replace: ['field' => $field],
                );
            }
        }

        $this->rejectUnknown($request, self::UPDATE, self::IGNORED);

        $price = $this->mutate($request, self::EXPANDABLE, fn () => $this->prices->update($price, $this->body($request)));

        return (new PriceResource($price))->response()->setStatusCode(200);
    }
}
