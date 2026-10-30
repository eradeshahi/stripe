<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\InvoiceRetryRequest;
use App\Jobs\GenerateInvoiceJob;
use App\Jobs\SendPaymentWebhook;
use App\Models\Invoice;
use App\Models\WebhookRequest;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Repositories\Contracts\SubscriptionRepositoryInterface;
use App\Services\Billing\InvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Response;

final class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceRepositoryInterface $invoices,
        private readonly SubscriptionRepositoryInterface $subscriptions,
        private readonly InvoiceService $invoiceService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'due_at_before', 'subscription_id']);
        $paginated = $this->invoices->paginate($filters, (int) $request->input('per_page', 15));

        return response()->json($paginated);
    }

    public function show(string $invoiceId): JsonResponse
    {
        $invoice = Invoice::query()->with(['subscription', 'lineItems'])->find($invoiceId);

        abort_if(! $invoice, Response::HTTP_NOT_FOUND, 'Invoice not found');

        return response()->json($invoice);
    }

    public function generate(Request $request): JsonResponse
    {
        $subscriptionId = $request->input('subscription_id');

        abort_if(! $subscriptionId, Response::HTTP_BAD_REQUEST, 'subscription_id is required');

        $subscription = $this->subscriptions->findById($subscriptionId);

        abort_if(! $subscription, Response::HTTP_NOT_FOUND, 'Subscription not found');

        $invoice = $this->invoiceService->generateForSubscription($subscription, $request->all());

        return response()->json($invoice, Response::HTTP_CREATED);
    }

    public function retryWebhook(InvoiceRetryRequest $request, string $invoiceId): JsonResponse
    {
        $invoice = Invoice::query()->find($invoiceId);

        abort_if(! $invoice, Response::HTTP_NOT_FOUND, 'Invoice not found');

        $webhook = WebhookRequest::query()->find($request->validated('webhook_id'));

        abort_if(! $webhook, Response::HTTP_NOT_FOUND, 'Webhook request not found');
        abort_if($webhook->invoice_id !== $invoice->id, Response::HTTP_BAD_REQUEST, 'Webhook does not belong to invoice');

        SendPaymentWebhook::dispatch($webhook->id);

        return response()->json(['message' => 'Webhook retry dispatched'], Response::HTTP_ACCEPTED);
    }
}

