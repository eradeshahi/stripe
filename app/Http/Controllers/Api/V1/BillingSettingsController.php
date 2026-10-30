<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\BillingSettingsService;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\BillingSettingsResource;
use App\Models\BillingSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingSettingsController extends Controller
{
    use RejectsUnknownParameters;

    public function __construct(private readonly BillingSettingsService $settings) {}

    public function show(): BillingSettingsResource
    {
        return new BillingSettingsResource(BillingSettings::current());
    }

    public function update(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, BillingSettingsService::KEYS);

        return (new BillingSettingsResource($this->settings->update($request->all())))->response()->setStatusCode(200);
    }
}
