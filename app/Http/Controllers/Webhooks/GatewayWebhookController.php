<?php

namespace App\Http\Controllers\Webhooks;

use App\Billing\Services\PaymentService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GatewayWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments, string $gateway): JsonResponse
    {
        $payment = $payments->handleGatewayWebhook($gateway, $request);

        return response()->json(['received' => true] + ($payment ? [] : ['ignored' => true]));
    }
}
