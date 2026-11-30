<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\BillingMeter;
use App\Models\BillingSettings;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceLineItem;
use App\Models\MeterEvent;
use App\Models\Price;
use App\Models\UsageCorrection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * billing:usage:reconcile. A metered line is billed with the usage known at finalization; events that arrive later
 * (meters accept them up to 35 days back) or are cancelled afterwards change what was really used. Each such line is
 * recounted and the difference recorded as a UsageCorrection: by default it goes to the customer's next invoice as a
 * pending item, and with late_usage=record it is only recorded and announced. Nothing is dropped without a trace.
 */
class UsageReconciler
{
    /** Meter events are accepted this far back, so lines older than that cannot change any more. */
    public const WINDOW_DAYS = 35;

    public function __construct(
        private readonly UsageAggregator $usage,
        private readonly EventRecorder $events,
        private readonly BillingContext $context,
    ) {}

    /** @return array{checked: int, corrected: int, errors: int} */
    public function run(): array
    {
        $stats = ['checked' => 0, 'corrected' => 0, 'errors' => 0];

        InvoiceLineItem::withoutGlobalScopes()
            ->whereNotNull('usage')
            ->where('period_end', '>=', now()->subDays(self::WINDOW_DAYS + 1))
            ->whereIn('invoice_id', Invoice::withoutGlobalScopes()->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::Paid, InvoiceStatus::Uncollectible])->select('id'))
            ->chunkById(200, function ($lines) use (&$stats): void {
                foreach ($lines as $line) {
                    if (! $this->mayHaveChanged($line)) {
                        continue;
                    }

                    $stats['checked']++;

                    try {
                        $account = Account::query()->find($line->account_id);
                        $correction = $account ? $this->context->runAs($account, (bool) $line->livemode, fn () => $this->reconcile($line->id)) : null;
                        $correction && $stats['corrected']++;
                    } catch (Throwable $e) {
                        report($e);
                        $stats['errors']++;
                    }
                }
            });

        return $stats;
    }

    /** Recounts one finalized metered line; returns the correction it needed, if any. */
    public function reconcile(string $lineId): ?UsageCorrection
    {
        return DB::transaction(function () use ($lineId): ?UsageCorrection {
            // The line row is the lock: two runs never correct the same line twice.
            $line = InvoiceLineItem::query()->lockForUpdate()->find($lineId);
            $invoice = $line ? Invoice::query()->find($line->invoice_id) : null;
            $usage = $line?->usage ?? [];

            if (! $invoice || $invoice->status === InvoiceStatus::Draft || $invoice->status === InvoiceStatus::Void
                || ($usage['source'] ?? null) !== 'meter' || ($usage['billed_on_item'] ?? null) !== null) {
                return null;
            }

            $meter = BillingMeter::query()->find($usage['meter'] ?? null);
            $price = Price::query()->with('product')->find($line->price_id);

            if (! $meter || ! $price) {
                return null;
            }

            $billed = $this->billedQuantity($line);
            $now = $this->usage->quantityOf($this->usage->aggregate(
                $meter,
                $invoice->customer_id,
                CarbonImmutable::createFromTimestamp((int) $usage['start']),
                CarbonImmutable::createFromTimestamp((int) $usage['end']),
            ));

            if ($now === $billed) {
                return null;
            }

            $amount = $price->amountForQuantity($now, $invoice->currency) - $price->amountForQuantity($billed, $invoice->currency);
            $invoiceNext = BillingSettings::current()->lateUsage() === BillingSettings::LATE_USAGE_INVOICE && $amount !== 0;

            $correction = UsageCorrection::create([
                'invoice_id' => $invoice->id,
                'invoice_line_item_id' => $line->id,
                'customer_id' => $invoice->customer_id,
                'subscription_id' => $invoice->subscription_id,
                'billing_meter_id' => $meter->id,
                'price_id' => $price->id,
                'period_start' => CarbonImmutable::createFromTimestamp((int) $usage['start']),
                'period_end' => CarbonImmutable::createFromTimestamp((int) $usage['end']),
                'quantity_before' => $billed,
                'quantity_after' => $now,
                'amount' => $amount,
                'currency' => $invoice->currency,
                'status' => $invoiceNext ? UsageCorrection::INVOICED : UsageCorrection::RECORDED,
            ]);

            if ($invoiceNext) {
                $item = InvoiceItem::create([
                    'customer_id' => $invoice->customer_id,
                    'subscription_id' => $invoice->subscription_id,
                    'currency' => $invoice->currency,
                    'description' => "Usage correction for invoice {$invoice->number}: {$billed} → {$now} × {$price->product->name}",
                    'quantity' => 1,
                    'unit_amount' => $amount,
                    'amount' => $amount,
                    'tax_rate_ids' => $line->tax_rate_ids,
                    'period_start' => $correction->period_start,
                    'period_end' => $correction->period_end,
                    'usage' => ['source' => 'correction', 'correction' => $correction->id, 'corrects' => $line->id, 'quantity_before' => $billed, 'quantity_after' => $now],
                ])->refresh();

                $correction->update(['invoice_item_id' => $item->id]);
                $this->events->record('invoiceitem.created', $item);
            }

            $this->events->record('billing.usage_correction.created', $correction->refresh());

            return $correction;
        });
    }

    /** What the line stands at: its own quantity, or the latest correction of it. */
    private function billedQuantity(InvoiceLineItem $line): int
    {
        return UsageCorrection::query()->where('invoice_line_item_id', $line->id)->latest('created_at')->latest('id')->value('quantity_after') ?? (int) $line->quantity;
    }

    /** Cheap pre-check: an event of this meter and customer in the window, received or cancelled after the last count. */
    private function mayHaveChanged(InvoiceLineItem $line): bool
    {
        $usage = $line->usage ?? [];

        if (($usage['source'] ?? null) !== 'meter' || ($usage['billed_on_item'] ?? null) !== null || ! isset($usage['meter'], $usage['start'], $usage['end'], $usage['computed_at'])) {
            return false;
        }

        $since = CarbonImmutable::createFromTimestamp((int) $usage['computed_at']);
        $last = UsageCorrection::withoutGlobalScopes()->where('invoice_line_item_id', $line->id)->max('created_at');
        $since = $last ? $since->max(CarbonImmutable::parse($last)) : $since;
        $customerId = Invoice::withoutGlobalScopes()->whereKey($line->invoice_id)->value('customer_id');

        return MeterEvent::withoutGlobalScopes()
            ->where('billing_meter_id', $usage['meter'])
            ->where('customer_id', $customerId)
            ->where('timestamp', '>=', CarbonImmutable::createFromTimestamp((int) $usage['start']))
            ->where('timestamp', '<', CarbonImmutable::createFromTimestamp((int) $usage['end']))
            // Second resolution: an event of the same second as the count may have come after it, so it is looked at again.
            ->where(fn ($q) => $q->where('created_at', '>=', $since)->orWhere('cancelled_at', '>=', $since))
            ->exists();
    }
}
