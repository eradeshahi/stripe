<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Repositories\Contracts\WebhookRepositoryInterface;
use App\Services\Billing\InvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

final class WebhookController extends Controller
{
    public function __construct(
        private readonly InvoiceRepositoryInterface $invoices,
        private readonly WebhookRepositoryInterface $webhooks,
        private readonly InvoiceService $invoiceService,
    ) {
    }

    public function payment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_code' => ['required', 'string'],
            'status' => ['required', 'in:paid,failed'],
            'transaction_reference' => ['nullable', 'string'],
            'amount_paid_cents' => ['nullable', 'integer'],
            'paid_at' => ['nullable', 'date'],
        ]);

        $this->verifySignature($request);

        $invoice = $this->invoices->findByCode($validated['invoice_code']);

        abort_if(! $invoice, Response::HTTP_NOT_FOUND, 'Invoice not found');

        $webhook = $invoice->webhookRequests()->latest()->first();

        $validated['status'] === 'paid'
            ? $this->invoiceService->markAsPaid($invoice, $validated)
            : $this->invoiceService->markAsFailed($invoice, $validated);

        if ($webhook) {
            $this->webhooks->markAsAcknowledged($webhook);
        }

        return response()->json(['message' => 'Webhook processed'], Response::HTTP_OK);
    }

    private function verifySignature(Request $request): void
    {
        $signature = $request->header('X-Signature');
        $secret = Config::get('services.payment.webhook_secret');

        $computed = hash_hmac('sha256', $request->getContent(), $secret ?? '');

        abort_if(! hash_equals($computed, (string) $signature), Response::HTTP_FORBIDDEN, 'Invalid signature');
    }

}

