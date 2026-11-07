<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Payments\RefundRecorder;
use App\Billing\Payments\RefundStatus;
use App\Billing\Services\PaymentService;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\RefundResource;
use App\Http\Rules\Metadata;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Refund records: references to refunds made elsewhere, or refunds issued through the payment's own gateway. */
class RefundsController extends Controller
{
    public function __construct(private readonly RefundRecorder $refunds) {}

    public function index(Request $request, Payment $payment): JsonResponse
    {
        return response()->json(Page::of(Refund::query()->where('payment_id', $payment->id), $request, RefundResource::class));
    }

    public function show(Payment $payment, string $refund): RefundResource
    {
        return new RefundResource($this->find($payment, $refund));
    }

    public function store(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in([RefundStatus::Pending->value, RefundStatus::Succeeded->value])],
            'reason' => ['nullable', Rule::in(['duplicate', 'fraudulent', 'requested_by_customer', 'other'])],
            'metadata' => ['nullable', new Metadata],
        ]);

        $data['metadata'] = isset($data['metadata']) ? Metadata::normalize($data['metadata']) : null;

        // Without a reference the refund is issued through the payment's gateway (capability `refunds`).
        $refund = filled($data['reference'] ?? null)
            ? $this->refunds->record($payment, $data)
            : app(PaymentService::class)->refundAtGateway($payment, $data);

        return (new RefundResource($refund))->response()->setStatusCode(200);
    }

    /** Report the outcome of a pending refund, or that a succeeded one bounced (record-only gateways). */
    public function update(Request $request, Payment $payment, string $refund): RefundResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([RefundStatus::Succeeded->value, RefundStatus::Failed->value, RefundStatus::Canceled->value])],
        ]);

        return new RefundResource($this->refunds->report($this->find($payment, $refund), RefundStatus::from($data['status'])));
    }

    private function find(Payment $payment, string $id): Refund
    {
        return Refund::query()->where('payment_id', $payment->id)->findOrFail($id);
    }
}
