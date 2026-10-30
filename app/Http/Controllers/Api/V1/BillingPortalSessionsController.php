<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\PortalSessionService;
use App\Billing\Support\Expand;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Controller;
use App\Http\Resources\BillingPortalSessionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BillingPortalSessionsController extends Controller
{
    use HandlesCatalogRequests, ParsesSubscriptionInput;

    public function __construct(private readonly PortalSessionService $sessions) {}

    public function store(Request $request): JsonResponse
    {
        $session = $this->mutate($request, ['configuration'], fn () => $this->sessions->create($this->input($request)));

        return BillingPortalSessionResource::make($session)->response()->setStatusCode(200);
    }
}
