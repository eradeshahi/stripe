<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\TaxSettingsService;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\TaxSettingsResource;
use App\Models\TaxSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxSettingsController extends Controller
{
    use RejectsUnknownParameters;

    public function __construct(private readonly TaxSettingsService $settings) {}

    public function show(): TaxSettingsResource
    {
        return new TaxSettingsResource(TaxSettings::current());
    }

    public function update(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, ['defaults', 'head_office']);

        return (new TaxSettingsResource($this->settings->update($request->except('expand'))))->response()->setStatusCode(200);
    }
}
