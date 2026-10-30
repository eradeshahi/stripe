<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Events\Invoice\InvoiceFailed;
use App\Events\Invoice\InvoiceGenerated;
use App\Events\Invoice\InvoicePaid;
use App\Jobs\SendPaymentWebhook;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Repositories\Contracts\InvoiceRepositoryInterface;
use App\Repositories\Contracts\WebhookRepositoryInterface;
use App\Services\Integrations\PaymentWebhookClient;
use App\Services\Logging\AuditLogger;
use App\Support\DTOs\InvoiceData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InvoiceService
{
    public function __construct(
        private readonly InvoiceRepositoryInterface $invoices,
        private readonly WebhookRepositoryInterface $webhooks,
        private readonly ProrationService $proration,
        private readonly UsageCalculator $usageCalculator,
        private readonly AuditLogger $auditLogger,
        private readonly PaymentWebhookClient $paymentWebhookClient,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function generateForSubscription(Subscription $subscription, array $options = []): Invoice
    {
        return DB::transaction(function () use ($subscription, $options): Invoice {
            $periodStart = $subscription->billing_cycle_anchor
                ? $subscription->billing_cycle_anchor->copy()
                : CarbonImmutable::now();

            $periodEnd = $periodStart->addMonths($subscription->plan->interval_count ?? 1);

            $lineItems = array_merge(
                $this->buildPlanLineItems($subscription),
                $this->buildAddonLineItems($subscription),
                $this->proration->calculate($subscription, $options),
                $this->usageCalculator->collectLineItems($subscription, $periodStart, $periodEnd),
            );

            $discountItems = Arr::get($options, 'discount_items', []);

            $dueDate = $options['due_at'] ?? $periodStart->addDays((int) Config::get('billing.payment_terms_days', 7))->toIso8601String();

            $payload = [
                'subscription_id' => $subscription->id,
                'currency' => $subscription->plan->currency_code,
                'due_at' => $dueDate,
                'billing_period_start' => $periodStart->toIso8601String(),
                'billing_period_end' => $periodEnd->toIso8601String(),
                'line_items' => array_merge($lineItems, $discountItems),
                'metadata' => [
                    'invoice_reference' => Str::uuid()->toString(),
                ],
            ];

            $invoice = $this->invoices->create($subscription, new InvoiceData($payload));

            $subscription->update([
                'latest_invoice_id' => $invoice->id,
            ]);

            $this->auditLogger->logInvoiceGenerated($invoice);

            event(new InvoiceGenerated($invoice));

            $this->queuePaymentWebhook($invoice);

            return $invoice;
        });
    }

    public function markAsPaid(Invoice $invoice, array $payload): Invoice
    {
        $invoice->load(['subscription.plan']);

        $invoice->fill([
            'status' => 'paid',
            'amount_paid_cents' => $payload['amount_paid_cents'] ?? $invoice->amount_due_cents,
            'paid_at' => $payload['paid_at'] ?? now(),
            'external_payment_reference' => $payload['transaction_reference'] ?? null,
        ])->save();

        $invoice->subscription->update([
            'status' => 'active',
            'billing_cycle_anchor' => $this->nextBillingAnchor(
                $invoice->subscription->plan->interval ?? 'monthly',
                $invoice->subscription->plan->interval_count ?? 1,
            ),
        ]);

        $this->auditLogger->logInvoicePaid($invoice);

        event(new InvoicePaid($invoice));

        return $invoice->refresh();
    }

    public function markAsFailed(Invoice $invoice, array $context = []): Invoice
    {
        $invoice->load(['subscription.plan']);

        $invoice->fill([
            'status' => 'failed',
        ])->save();

        $this->auditLogger->logInvoiceFailed($invoice);

        event(new InvoiceFailed($invoice));

        $invoice->subscription->update([
            'status' => 'past_due',
        ]);

        return $invoice->refresh();
    }

    private function nextBillingAnchor(string $interval, int $count = 1): string
    {
        return match ($interval) {
            'daily' => now()->addDays($count)->toIso8601String(),
            'weekly' => now()->addWeeks($count)->toIso8601String(),
            'yearly' => now()->addYears($count)->toIso8601String(),
            default => now()->addMonths($count)->toIso8601String(),
        };
    }

    private function queuePaymentWebhook(Invoice $invoice): void
    {
        $invoice->load(['subscription.customer', 'subscription.plan']);

        $payload = [
            'invoice_code' => $invoice->invoice_code,
            'customer_id' => $invoice->subscription->customer->customer_code,
            'amount_due' => $invoice->amount_due_cents,
            'currency' => $invoice->currency_code,
            'plan_code' => $invoice->subscription->plan->code,
            'due_at' => $invoice->due_at?->toIso8601String(),
        ];

        $webhook = $this->webhooks->createForInvoice($invoice, [
            'target_service' => 'payment',
            'http_method' => 'POST',
            'url' => Config::get('services.payment.endpoint').'/invoices/pay',
            'payload' => $payload,
            'headers' => [
                'X-Signature' => $this->paymentWebhookClient->generateSignature($payload),
            ],
            'status' => 'pending',
            'attempt' => 0,
            'max_attempts' => Config::get('billing.payment_webhook_attempts', 5),
        ]);

        SendPaymentWebhook::dispatch($webhook->id);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildPlanLineItems(Subscription $subscription): array
    {
        return [
            [
                'description' => sprintf('Plan %s', $subscription->plan->name),
                'quantity' => 1,
                'unit_amount_cents' => $subscription->plan->base_amount_cents,
                'total_cents' => $subscription->plan->base_amount_cents,
                'type' => 'plan',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildAddonLineItems(Subscription $subscription): array
    {
        return $subscription->items()
            ->where('usage_type', 'licensed')
            ->get()
            ->map(static function ($item) {
                $quantity = $item->quantity ?? 1;
                $unit = $item->unit_amount_cents ?? 0;

                return [
                    'description' => sprintf('Addon %s', $item->addon_code ?? 'item'),
                    'quantity' => $quantity,
                    'unit_amount_cents' => $unit,
                    'total_cents' => $quantity * $unit,
                    'type' => 'addon',
                ];
            })
            ->values()
            ->all();
    }
}

