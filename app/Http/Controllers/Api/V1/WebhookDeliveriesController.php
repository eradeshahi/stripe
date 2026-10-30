<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\WebhookEndpointService;
use App\Billing\Support\Expand;
use App\Http\Controllers\Controller;
use App\Http\Resources\WebhookDeliveryResource;
use App\Models\WebhookDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookDeliveriesController extends Controller
{
    public function show(Request $request, WebhookDelivery $webhookDelivery): WebhookDeliveryResource
    {
        Expand::parse($request, ['attempts']);

        return new WebhookDeliveryResource($webhookDelivery->load('deliveryAttempts'));
    }

    public function resend(WebhookDelivery $webhookDelivery, WebhookEndpointService $endpoints): JsonResponse
    {
        $delivery = $endpoints->resend($webhookDelivery->event()->firstOrFail(), $webhookDelivery->endpoint()->firstOrFail());

        return (new WebhookDeliveryResource($delivery))->response()->setStatusCode(200);
    }
}
