<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\BillingMeterService;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\BillingMeterResource;
use App\Models\BillingMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingMetersController extends Controller
{
    public function __construct(private readonly BillingMeterService $meters) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:active,inactive']]);

        $query = BillingMeter::query()->when($request->query('status'), fn ($q, $status) => $q->where('status', $status));

        return response()->json(Page::of($query, $request, BillingMeterResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:250'],
            'event_name' => ['required', 'string', 'max:100'],
            'default_aggregation' => ['required', 'array'],
            'default_aggregation.formula' => ['required', 'in:sum,count,last'],
            'customer_mapping' => ['nullable', 'array'],
            'customer_mapping.type' => ['required_with:customer_mapping', 'in:by_id'],
            'customer_mapping.event_payload_key' => ['required_with:customer_mapping', 'string', 'max:100'],
            'value_settings' => ['nullable', 'array'],
            'value_settings.event_payload_key' => ['required_with:value_settings', 'string', 'max:100'],
            'event_time_window' => ['nullable', 'in:day,hour'],
        ]);

        return (new BillingMeterResource($this->meters->create($data)))->response()->setStatusCode(200);
    }

    public function show(BillingMeter $meter): BillingMeterResource
    {
        return new BillingMeterResource($meter);
    }

    public function update(Request $request, BillingMeter $meter): BillingMeterResource
    {
        foreach (array_keys($request->except('display_name')) as $param) {
            throw new BillingException('Received unknown parameter: :param', param: $param, errorCode: 'parameter_unknown', replace: ['param' => $param]);
        }

        $data = $request->validate(['display_name' => ['required', 'string', 'max:250']]);

        return new BillingMeterResource($this->meters->rename($meter, $data['display_name']));
    }

    public function deactivate(BillingMeter $meter): BillingMeterResource
    {
        return new BillingMeterResource($this->meters->deactivate($meter));
    }

    public function reactivate(BillingMeter $meter): BillingMeterResource
    {
        return new BillingMeterResource($this->meters->reactivate($meter));
    }
}
