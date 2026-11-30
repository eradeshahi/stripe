<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\BillingMeter;
use App\Models\Discount;
use App\Models\Invoice;
use App\Models\InvoiceLineItem;
use App\Models\Price;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * billing:invoices:verify. Replays finalized invoices from what they stored and reports every difference: the money
 * math of each line and of the totals, recomputed by the same InvoiceCalculator from the lines' amounts, discounts,
 * credits and tax rates; and the usage of each metered line, recounted from the meter events as they stood at
 * `usage.computed_at`. An invoice finalized with older calculation rules is reported as such, not as a mismatch.
 */
class InvoiceVerifier
{
    public function __construct(
        private readonly InvoiceCalculator $calculator,
        private readonly InvoiceService $invoices,
        private readonly UsageAggregator $usage,
        private readonly BillingContext $context,
    ) {}

    /** @return array{checked: int, failed: int, skipped: int, issues: array<string, list<string>>} */
    public function run(int $days, array $only = []): array
    {
        $report = ['checked' => 0, 'failed' => 0, 'skipped' => 0, 'issues' => []];

        Invoice::withoutGlobalScopes()
            ->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::Paid, InvoiceStatus::Uncollectible, InvoiceStatus::Void])
            ->when($only !== [], fn ($q) => $q->whereIn('id', $only), fn ($q) => $q->where('finalized_at', '>=', now()->subDays($days)))
            ->chunkById(100, function ($chunk) use (&$report): void {
                foreach ($chunk as $found) {
                    $account = Account::query()->find($found->account_id);

                    if (! $account) {
                        continue;
                    }

                    try {
                        $issues = $this->context->runAs($account, (bool) $found->livemode, fn () => $this->verify(Invoice::query()->findOrFail($found->id)));
                    } catch (Throwable $e) {
                        report($e);
                        $issues = ['could not be replayed: '.$e->getMessage()];
                    }

                    if ($issues === null) {
                        $report['skipped']++;

                        continue;
                    }

                    $report['checked']++;

                    if ($issues !== []) {
                        $report['failed']++;
                        $report['issues'][$found->id] = $issues;
                    }
                }
            });

        return $report;
    }

    /**
     * Differences between what the invoice stored and its replay; [] when it matches, null when it cannot be replayed
     * by this code (a draft, older calculation rules, or tax looked up from the customer's location at the time).
     *
     * @return list<string>|null
     */
    public function verify(Invoice $invoice): ?array
    {
        if ($invoice->status === InvoiceStatus::Draft || $invoice->calculation_version !== InvoiceCalculator::VERSION || $invoice->automatic_tax_enabled) {
            return null;
        }

        $lines = $invoice->lines()->orderBy('id')->get();

        return [...$this->money($invoice, $lines), ...$this->usageOf($invoice, $lines)];
    }

    /**
     * @param  Collection<int, InvoiceLineItem>  $lines
     * @return list<string>
     */
    private function money(Invoice $invoice, Collection $lines): array
    {
        $result = $this->calculator->compute(
            $lines->map(fn (InvoiceLineItem $line) => $this->invoices->calculatorLine($line))->all(),
            $this->invoiceDiscounts($invoice, $lines),
            $invoice->currency,
            $this->invoices->ids($invoice->default_tax_rates),
            ! in_array($invoice->customer_tax_exempt, [null, 'none'], true),
        );

        $issues = [];

        foreach ($lines->values() as $i => $line) {
            foreach (['exempt_amount', 'discount_amount', 'tax_amount'] as $field) {
                if ((int) $line->{$field} !== (int) $result['lines'][$i][$field]) {
                    $issues[] = "line {$line->id} {$field}: stored {$line->{$field}}, replayed {$result['lines'][$i][$field]}";
                }
            }
        }

        foreach (['subtotal' => 'subtotal', 'total_discount_amount' => 'discount_total', 'tax' => 'tax', 'total' => 'total'] as $field => $key) {
            if ((int) $invoice->{$field} !== (int) $result[$key]) {
                $issues[] = "{$field}: stored {$invoice->{$field}}, replayed {$result[$key]}";
            }
        }

        return $issues;
    }

    /**
     * The invoice-level discounts that applied: pinned ones in their order, else the ones its totals name (line-level
     * discounts travel with their lines), oldest first as at finalization.
     *
     * @param  Collection<int, InvoiceLineItem>  $lines
     * @return Collection<int, Discount>
     */
    private function invoiceDiscounts(Invoice $invoice, Collection $lines): Collection
    {
        $lineLevel = $lines->flatMap(fn (InvoiceLineItem $line) => $line->discount_ids ?? [])->unique();
        $ids = $invoice->discount_ids ?? collect($invoice->total_discount_amounts ?? [])->pluck('discount')->filter()->diff($lineLevel)->values()->all();
        $found = Discount::withTrashed()->with('coupon')->whereIn('id', $ids)->get()->keyBy('id');
        $discounts = collect($ids)->map(fn (string $id) => $found[$id] ?? null)->filter()->values();

        return $invoice->discount_ids !== null ? $discounts : $discounts->sortBy('start')->values();
    }

    /**
     * @param  Collection<int, InvoiceLineItem>  $lines
     * @return list<string>
     */
    private function usageOf(Invoice $invoice, Collection $lines): array
    {
        $issues = [];

        foreach ($lines as $line) {
            $usage = $line->usage ?? [];

            if (($usage['source'] ?? null) !== 'meter' || ($usage['billed_on_item'] ?? null) !== null) {
                continue;
            }

            $meter = BillingMeter::query()->find($usage['meter'] ?? null);

            if (! $meter) {
                $issues[] = "line {$line->id}: meter {$usage['meter']} no longer exists";

                continue;
            }

            $replayed = $this->usage->quantityOf($this->usage->aggregate(
                $meter,
                $invoice->customer_id,
                CarbonImmutable::createFromTimestamp((int) $usage['start']),
                CarbonImmutable::createFromTimestamp((int) $usage['end']),
                asOf: CarbonImmutable::createFromTimestamp((int) $usage['computed_at']),
            ));

            if ($replayed !== (int) $usage['quantity'] || (int) $line->quantity !== (int) $usage['quantity']) {
                $issues[] = "line {$line->id} usage: billed {$line->quantity}, recorded {$usage['quantity']}, replayed {$replayed}";
            }

            $price = Price::query()->find($line->price_id);
            $expected = $price?->amountForQuantity((int) $line->quantity, $invoice->currency);

            if ($expected !== null && $expected !== (int) $line->amount) {
                $issues[] = "line {$line->id} amount: stored {$line->amount}, {$line->quantity} at its price is {$expected}";
            }
        }

        return $issues;
    }
}
