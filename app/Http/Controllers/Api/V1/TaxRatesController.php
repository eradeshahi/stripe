<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\TaxRateService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaxRateResource;
use App\Models\TaxRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxRatesController extends Controller
{
    use HandlesCatalogRequests, RejectsUnknownParameters;

    private const UPDATE = ['active', 'description', 'display_name', 'jurisdiction', 'metadata'];

    private const CREATE = [...self::UPDATE, 'inclusive', 'percentage', 'country', 'state', 'tax_type'];

    private const IGNORED = ['effective_percentage', 'flat_amount', 'rate_type', 'jurisdiction_level'];

    public function __construct(private readonly TaxRateService $rates) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, [], list: true);

        // Rates that automatic tax created on the fly are an implementation detail of the invoices that use them.
        $query = TaxRate::query()->where('automatic', false)
            ->when($request->has('active'), fn ($q) => $q->where('active', $request->boolean('active')))
            ->when($request->has('inclusive'), fn ($q) => $q->where('inclusive', $request->boolean('inclusive')));

        return response()->json(Page::of($query, $request, TaxRateResource::class));
    }

    public function show(Request $request, TaxRate $taxRate): TaxRateResource
    {
        Expand::parse($request, []);

        return new TaxRateResource($taxRate);
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, self::CREATE, self::IGNORED);

        $rate = $this->mutate($request, [], fn () => $this->rates->create($this->body($request)));

        return (new TaxRateResource($rate))->response()->setStatusCode(200);
    }

    public function update(Request $request, TaxRate $taxRate): JsonResponse
    {
        $this->rejectUnknown($request, self::UPDATE, self::IGNORED);

        $rate = $this->mutate($request, [], fn () => $this->rates->update($taxRate, $this->body($request)));

        return (new TaxRateResource($rate))->response()->setStatusCode(200);
    }
}
