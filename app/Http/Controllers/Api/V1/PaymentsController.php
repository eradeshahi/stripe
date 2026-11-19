<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Enums\PaymentStatus;
use App\Billing\Exceptions\BillingException;
use App\Billing\Payments\PaymentManager;
use App\Billing\Services\PaymentService;
use App\Billing\Support\BillingContext;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Billing\Support\RedirectUrlGuard;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentsController extends Controller
{
    private const EXPANDABLE = ['invoice', 'customer'];

    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentManager $providers,
        private readonly BillingContext $context,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $status = $request->query('status');

        if ($status !== null && (! is_string($status) || PaymentStatus::tryFrom($status) === null)) {
            throw BillingException::invalid('Invalid status filter.', 'status');
        }

        $query = Payment::query()
            ->with(Expand::relations($request))
            ->when($request->query('invoice'), fn ($q, $id) => $q->where('invoice_id', $id))
            ->when($request->query('customer'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($request->query('provider'), fn ($q, $name) => $q->where('provider', $name))
            ->when($request->query('payment_gateway'), fn ($q, $id) => $q->where('payment_gateway_id', $id))
            ->when($status, fn ($q, $value) => $q->where('status', $value))
            ->when($request->has('requires_refund'), fn ($q) => $request->boolean('requires_refund') ? $q->whereNotNull('requires_refund_at') : $q->whereNull('requires_refund_at'));

        return response()->json(Page::of($query, $request, PaymentResource::class));
    }

    public function show(Request $request, Payment $payment): PaymentResource
    {
        Expand::parse($request, self::EXPANDABLE);

        return new PaymentResource($payment->load(Expand::relations($request)));
    }

    /**
     * Start a customer-present payment for an open invoice; the response carries the redirect_url. Without a gateway
     * able to collect it: 400 payment_gateway_unavailable.
     */
    public function store(Request $request): PaymentResource
    {
        $data = $request->validate([
            'invoice' => ['required', 'string', new TenantExists(Invoice::class)],
            'provider' => ['nullable', 'string', Rule::in($this->providers->available())],
            'payment_gateway' => ['nullable', 'string', 'max:40'],
            'return_url' => ['nullable', 'url:http,https', 'max:2048', $this->context->livemode() ? 'starts_with:https://' : 'string'],
            'metadata' => ['nullable', new Metadata],
        ]);

        $payment = $this->payments->start(
            Invoice::query()->findOrFail($data['invoice']),
            $data['provider'] ?? null,
            array_filter(['return_url' => app(RedirectUrlGuard::class)->assert($data['return_url'] ?? null, 'return_url'), 'payment_gateway' => $data['payment_gateway'] ?? null]),
        );

        if (isset($data['metadata']) && $payment->metadata === null) {
            $payment->update(['metadata' => Metadata::normalize($data['metadata'])]);
        }

        return new PaymentResource($payment);
    }
}
