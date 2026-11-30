<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\UsageCorrectionResource;
use App\Http\Rules\TenantExists;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\UsageCorrection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Differences found when finalized metered lines were recounted (billing:usage:reconcile). Read only. */
class UsageCorrectionsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer' => ['nullable', 'string', new TenantExists(Customer::class)],
            'invoice' => ['nullable', 'string', new TenantExists(Invoice::class)],
            'status' => ['nullable', Rule::in([UsageCorrection::INVOICED, UsageCorrection::RECORDED])],
        ]);

        $query = UsageCorrection::query()
            ->when($data['customer'] ?? null, fn ($q, $customer) => $q->where('customer_id', $customer))
            ->when($data['invoice'] ?? null, fn ($q, $invoice) => $q->where('invoice_id', $invoice))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status));

        return response()->json(Page::of($query, $request, UsageCorrectionResource::class));
    }

    public function show(UsageCorrection $usageCorrection): UsageCorrectionResource
    {
        return new UsageCorrectionResource($usageCorrection);
    }
}
