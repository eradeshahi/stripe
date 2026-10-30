<?php

namespace App\Http\Controllers\Webhooks;

use App\Billing\Services\PaymentService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentCallbackController extends Controller
{
    public function __invoke(Request $request, PaymentService $payments, string $provider): JsonResponse
    {
        $payments->handleWebhook($provider, $request);

        return response()->json(['received' => true]);
    }
}
