<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Integrations\DiscountClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DiscountController extends Controller
{
    public function __construct(private readonly DiscountClient $discountClient)
    {
    }

    public function validateCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'discount_code' => ['required', 'string'],
            'customer_id' => ['required', 'string'],
            'plan_code' => ['required', 'string'],
        ]);

        $response = $this->discountClient->validate(
            $validated['discount_code'],
            $validated['customer_id'],
            $validated['plan_code'],
        );

        return response()->json([
            'valid' => $response->isValid(),
            'discount_code' => $response->discountCode(),
            'discount_percentage' => $response->percentage(),
            'discount_amount_cents' => $response->amountCents(),
        ], Response::HTTP_OK);
    }
}

