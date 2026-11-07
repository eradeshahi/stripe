<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoicePaymentResource;
use App\Models\InvoicePayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoicePaymentsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');

        if ($status !== null && ! in_array($status, ['open', 'paid', 'canceled'], true)) {
            throw BillingException::invalid('Invalid status filter.', 'status');
        }

        // Only settled payments are ledgered, so open/canceled never match.
        $query = InvoicePayment::query()
            ->when($request->query('invoice'), fn ($q, $id) => $q->where('invoice_id', $id))
            ->when($request->query('payment'), fn ($q, $id) => $q->where('payment_id', $id))
            ->when($status !== null && $status !== 'paid', fn ($q) => $q->whereRaw('1 = 0'));

        return response()->json(Page::of($query, $request, InvoicePaymentResource::class, '/v1/invoice_payments'));
    }

    public function show(string $payment): JsonResponse
    {
        $row = InvoicePayment::query()->find($payment) ?? throw BillingException::missing("No such invoice payment: ':id'", replace: ['id' => $payment]);

        return InvoicePaymentResource::make($row)->response()->setStatusCode(200);
    }
}
