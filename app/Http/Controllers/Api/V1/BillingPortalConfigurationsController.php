<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\PortalConfigurationService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Controller;
use App\Http\Resources\BillingPortalConfigurationResource;
use App\Models\BillingPortalConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingPortalConfigurationsController extends Controller
{
    use ParsesSubscriptionInput;

    public function __construct(private readonly PortalConfigurationService $configurations) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, [], list: true);
        $this->configurations->default();

        $query = BillingPortalConfiguration::query();

        foreach (['active' => 'active', 'is_default' => 'default_flag'] as $filter => $column) {
            if (($value = $request->query($filter)) !== null) {
                if (! in_array($value, ['true', 'false', '1', '0', true, false], true)) {
                    throw BillingException::invalid('Invalid :filter filter.', $filter, replace: ['filter' => $filter]);
                }

                $on = in_array($value, ['true', '1', true], true);
                $filter === 'active' ? $query->where($column, $on) : ($on ? $query->where($column, true) : $query->whereNull($column));
            }
        }

        return response()->json(Page::of($query, $request, BillingPortalConfigurationResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->respond($this->configurations->create($this->input($request)));
    }

    public function show(BillingPortalConfiguration $configuration): JsonResponse
    {
        return $this->respond($configuration);
    }

    public function update(Request $request, BillingPortalConfiguration $configuration): JsonResponse
    {
        return $this->respond($this->configurations->update($configuration, $this->input($request)));
    }

    private function respond(BillingPortalConfiguration $configuration): JsonResponse
    {
        return BillingPortalConfigurationResource::make($configuration)->response()->setStatusCode(200);
    }
}
