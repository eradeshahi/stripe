<?php

namespace App\Billing\Services;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\PaymentStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Payments\RefundStatus;
use App\Billing\Reports\CsvCell;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only reports for the active BillingContext, shared by the dashboard Reports page and report runs.
 * Months are UTC calendar months and an interval's ends are inclusive. Amounts are integer minor units, one
 * currency per row, and include tax.
 *
 * Revenue is what invoices were paid (the invoice payment ledger, out-of-band included) minus succeeded refunds
 * and the money post-payment credit notes returned (refunds, out-of-band). Pre-payment credit notes never reach the
 * ledger. Customer balance is not revenue: a note's balance credit (credit_amount) is left out, it lowers revenue once,
 * when a later invoice consumes it and collects that much less. A refund recorded with a payment and also named by a
 * credit note of its invoice (by its re_ id or its reference) counts once, through the note.
 * Refunds count only for payments the ledger counts (Payment::inLedger): an unkept amount mismatch, or money that
 * arrived for an invoice already paid or void (payment.requires_refund), returns money that was never revenue, and so
 * does the over-collected part of a payment the merchant reported for less under its reference.
 */
class ReportingService
{
    public const DUNNING_OUTCOMES = ['recovered', 'canceled', 'uncollectible', 'unpaid', 'in_progress'];

    public function __construct(private readonly MetricsService $metrics) {}

    /** @return list<string> Y-m of every month the interval touches */
    public function months(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $months = [];

        for ($cursor = $from->utc()->startOfMonth(); $cursor <= $to; $cursor = $cursor->addMonthNoOverflow()) {
            $months[] = $cursor->format('Y-m');
        }

        return $months;
    }

    /**
     * @return list<array{month: string, currency: string, invoices_paid: int, gross: int, refunds: int, credit_notes: int, net: int}>
     */
    public function revenueByMonth(CarbonImmutable $from, CarbonImmutable $to, ?string $currency = null): array
    {
        $rows = [];

        foreach ($this->revenue($from, $to, $currency, fn (CarbonImmutable $at) => $at->format('Y-m')) as $key => $row) {
            [$month, $cur] = explode('|', $key);
            $rows[] = ['month' => $month, 'currency' => $cur] + $row;
        }

        usort($rows, fn (array $a, array $b) => [$a['month'], $a['currency']] <=> [$b['month'], $b['currency']]);

        return $rows;
    }

    /**
     * @return list<array{customer: string, name: ?string, email: ?string, currency: string, invoices_paid: int, gross: int, refunds: int, credit_notes: int, net: int}>
     */
    public function topCustomers(CarbonImmutable $from, CarbonImmutable $to, string $currency, int $limit = 10): array
    {
        $totals = $this->revenue($from, $to, $currency, fn (CarbonImmutable $at, string $customer) => $customer);

        uasort($totals, fn (array $a, array $b) => $b['net'] <=> $a['net']);
        $top = array_slice($totals, 0, $limit, true);
        $customers = Customer::withTrashed()->whereIn('id', array_map(fn (string $key) => explode('|', $key)[0], array_keys($top)))->get()->keyBy('id');
        $rows = [];

        foreach ($top as $key => $row) {
            $id = explode('|', $key)[0];
            $rows[] = ['customer' => $id, 'name' => $customers[$id]->name ?? null, 'email' => $customers[$id]->email ?? null, 'currency' => strtolower($currency)] + $row;
        }

        return $rows;
    }

    /**
     * @param  callable(CarbonImmutable, string): string  $group  group key from the money event's time and customer id
     * @return array<string, array{invoices_paid: int, gross: int, refunds: int, credit_notes: int, net: int}> keyed "<group>|<currency>"
     */
    private function revenue(CarbonImmutable $from, CarbonImmutable $to, ?string $currency, callable $group): array
    {
        $totals = [];
        $invoices = [];
        $bucket = function (CarbonInterface $at, string $customer, string $cur) use (&$totals, $group): string {
            $key = $group(CarbonImmutable::instance($at)->utc(), $customer).'|'.strtolower($cur);
            $totals[$key] ??= ['invoices_paid' => 0, 'gross' => 0, 'refunds' => 0, 'credit_notes' => 0, 'net' => 0];

            return $key;
        };
        $only = fn (Builder $query, string $column) => $currency !== null ? $query->where($column, strtolower($currency)) : $query;

        $payments = $only(InvoicePayment::query()
            ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
            ->whereBetween('invoice_payments.paid_at', [$from, $to])
            ->select(['invoice_payments.invoice_id', 'invoice_payments.amount', 'invoice_payments.currency', 'invoice_payments.paid_at', 'invoices.customer_id']), 'invoice_payments.currency');

        foreach ($payments->cursor() as $payment) {
            $key = $bucket($payment->paid_at, $payment->customer_id, $payment->currency);
            $totals[$key]['gross'] += $payment->amount;
            $invoices[$key][$payment->invoice_id] = true;
        }

        // "<invoice>|<reference>": a credit note names refunds of its own invoice, as the reversal of a refund reads it.
        $viaCreditNote = [];

        foreach (CreditNote::query()->where('status', 'issued')->whereNotNull('refunds')->select(['invoice_id', 'refunds'])->cursor() as $note) {
            foreach ($note->refunds as $entry) {
                filled($entry['reference'] ?? null) && $viaCreditNote[$note->invoice_id.'|'.$entry['reference']] = true;
            }
        }

        $refunds = $only(Refund::query()->where('status', RefundStatus::Succeeded)->whereBetween('created_at', [$from, $to])
            ->whereHas('payment', fn (Builder $q) => $q->where('status', PaymentStatus::Succeeded)->inLedger()), 'currency');
        $overCollected = $this->overCollectedRefunds();

        foreach ($refunds->cursor() as $refund) {
            $amount = $refund->amount - ($overCollected[$refund->id] ?? 0);

            if ($amount > 0 && ! isset($viaCreditNote[$refund->invoice_id.'|'.$refund->reference]) && ! isset($viaCreditNote[$refund->invoice_id.'|'.$refund->id])) {
                $totals[$bucket($refund->created_at, $refund->customer_id, $refund->currency)]['refunds'] += $amount;
            }
        }

        $notes = $only(CreditNote::query()->where('status', 'issued')->whereColumn('post_payment_amount', '>', 'credit_amount')
            ->whereRaw('coalesce(effective_at, created_at) between ? and ?', [$this->db($from), $this->db($to)]), 'currency');

        foreach ($notes->cursor() as $note) {
            $at = $note->effective_at ?? $note->created_at;
            $totals[$bucket($at, $note->customer_id, $note->currency)]['credit_notes'] += $note->post_payment_amount - $note->credit_amount;
        }

        foreach ($totals as $key => $row) {
            $totals[$key]['invoices_paid'] = count($invoices[$key] ?? []);
            $totals[$key]['net'] = $row['gross'] - $row['refunds'] - $row['credit_notes'];
        }

        return $totals;
    }

    /**
     * The gateway collected more than the merchant reported under the payment's reference: that part never reached the
     * ledger, so the first succeeded refunds of the payment return it and are left out, up to that amount.
     *
     * @return array<string, int> refund id => amount left out
     */
    private function overCollectedRefunds(): array
    {
        $out = [];
        $payments = Payment::query()->where('status', PaymentStatus::Succeeded)->whereNotNull('provider_details->over_collected_amount')
            ->select(['id', 'status', 'provider_details'])->cursor();

        foreach ($payments as $payment) {
            $left = $payment->overCollectedAmount();
            $refunds = Refund::query()->where('payment_id', $payment->id)->where('status', RefundStatus::Succeeded)->orderBy('created_at')->orderBy('id')->get(['id', 'amount']);

            foreach ($refunds as $refund) {
                if ($left < 1) {
                    break;
                }

                $out[$refund->id] = min($left, $refund->amount);
                $left -= $out[$refund->id];
            }
        }

        return $out;
    }

    /**
     * @return list<array{month: string, currency: string, new: int, expansion: int, contraction: int, churn: int, reactivation: int, net_new: int, mrr: int}>
     */
    public function mrrByMonth(CarbonImmutable $from, CarbonImmutable $to, ?string $currency = null): array
    {
        $rows = [];

        foreach ($currency !== null ? [strtolower($currency)] : $this->metrics->currencies() as $cur) {
            foreach ($this->metrics->mrrMovements($cur, $from, $to) as $row) {
                $rows[] = ['month' => $row['month'], 'currency' => $cur] + $row;
            }
        }

        usort($rows, fn (array $a, array $b) => [$a['month'], $a['currency']] <=> [$b['month'], $b['currency']]);

        return $rows;
    }

    /**
     * Subscriptions per status at the end of each month, replayed from subscription events.
     *
     * @return list<array{month: string, total: int, statuses: array<string, int>}>
     */
    public function subscriptionsByStatus(CarbonImmutable $from, CarbonImmutable $to, string $currency): array
    {
        $currency = strtolower($currency);
        $months = $this->months($from, $to);
        $ends = array_map(fn (string $month) => CarbonImmutable::createFromFormat('Y-m-d', $month.'-01', 'UTC')->endOfMonth()->getTimestamp(), $months);
        $current = [];
        $rows = [];

        $snapshot = function (string $month) use (&$current, &$rows): void {
            $counts = array_fill_keys(array_map(fn (SubscriptionStatus $status) => $status->value, SubscriptionStatus::cases()), 0);

            foreach ($current as $status) {
                $counts[$status]++;
            }

            $rows[] = ['month' => $month, 'total' => count($current), 'statuses' => $counts];
        };

        $events = Event::query()->whereIn('type', MetricsService::SUBSCRIPTION_EVENTS)
            ->orderBy('created_at')->orderBy('id')->select(['id', 'data', 'created_at'])->cursor();

        foreach ($events as $event) {
            $at = $event->created_at->getTimestamp();

            while (count($rows) < count($months) && $at > $ends[count($rows)]) {
                $snapshot($months[count($rows)]);
            }

            $data = $event->data;

            if (strtolower((string) ($data['currency'] ?? '')) === $currency && is_string($data['id'] ?? null) && SubscriptionStatus::tryFrom((string) ($data['status'] ?? ''))) {
                $current[$data['id']] = $data['status'];
            }
        }

        while (count($rows) < count($months)) {
            $snapshot($months[count($rows)]);
        }

        return $rows;
    }

    /**
     * Invoices that entered dunning (went past due after a failed payment or the grace window) by month, with what
     * became of them, plus the failed payment attempts reported that month. Recovery rate is recovered over
     * resolved (everything but in_progress), null while nothing is resolved.
     *
     * @return list<array{month: string, failed_attempts: int, invoices: int, amount: int, recovered: int, canceled: int, uncollectible: int, unpaid: int, in_progress: int, recovered_amount: int, recovery_rate: ?float}>
     */
    public function failedPayments(CarbonImmutable $from, CarbonImmutable $to, string $currency): array
    {
        $currency = strtolower($currency);
        $rows = [];

        foreach ($this->months($from, $to) as $month) {
            $rows[$month] = ['month' => $month, 'failed_attempts' => 0, 'invoices' => 0, 'amount' => 0]
                + array_fill_keys(self::DUNNING_OUTCOMES, 0) + ['recovered_amount' => 0, 'recovery_rate' => null];
        }

        $attempts = Event::query()->where('type', 'invoice.payment_failed')->whereBetween('created_at', [$from, $to])->select(['data', 'created_at'])->cursor();

        foreach ($attempts as $event) {
            if (strtolower((string) ($event->data['currency'] ?? '')) === $currency) {
                $rows[CarbonImmutable::instance($event->created_at)->format('Y-m')]['failed_attempts']++;
            }
        }

        $invoices = Invoice::query()->where('currency', $currency)->whereNotNull('dunning_started_at')->whereBetween('dunning_started_at', [$from, $to])->get();
        $dunned = Subscription::query()->whereIn('id', $invoices->pluck('subscription_id')->filter()->unique())->get()->keyBy('id');

        foreach ($invoices as $invoice) {
            $row = &$rows[$invoice->dunning_started_at->utc()->format('Y-m')];
            $subscription = $dunned[$invoice->subscription_id] ?? null;

            $outcome = match (true) {
                $invoice->status === InvoiceStatus::Paid => 'recovered',
                $invoice->status === InvoiceStatus::Uncollectible => 'uncollectible',
                $subscription?->status === SubscriptionStatus::Canceled && ($subscription->cancellation_details['reason'] ?? null) === 'payment_failed' => 'canceled',
                $invoice->status === InvoiceStatus::Open && $invoice->dunning_ended_at === null => 'in_progress',
                default => 'unpaid',
            };

            $row['invoices']++;
            $row['amount'] += $invoice->total;
            $row[$outcome]++;
            $outcome === 'recovered' && $row['recovered_amount'] += $invoice->amount_paid;
            unset($row);
        }

        foreach ($rows as &$row) {
            $resolved = $row['invoices'] - $row['in_progress'];
            $row['recovery_rate'] = $resolved > 0 ? round($row['recovered'] / $resolved * 100, 1) : null;
        }

        unset($row);

        return array_values($rows);
    }

    /**
     * Rows of an itemized report type, filtered by creation time and currency.
     *
     * @return Generator<int, array<string, string|int|bool|null>>
     */
    public function itemized(string $type, ?CarbonImmutable $from, CarbonImmutable $to, ?string $currency): Generator
    {
        $currency = $currency !== null ? strtolower($currency) : null;
        $scope = fn (Builder $query, bool $hasCurrency = true) => $query
            ->when($from, fn (Builder $q) => $q->where('created_at', '>=', $from))
            ->where('created_at', '<=', $to)
            ->when($hasCurrency && $currency, fn (Builder $q) => $q->where('currency', $currency));

        switch ($type) {
            case 'invoices.itemized':
                foreach ($scope(Invoice::query())->orderBy('id')->cursor() as $i) {
                    yield [
                        'invoice' => $i->id, 'number' => $i->number, 'customer' => $i->customer_id, 'customer_email' => $i->customer_email,
                        'subscription' => $i->subscription_id, 'status' => $i->status->value, 'billing_reason' => $i->billing_reason->value,
                        'collection_method' => $i->collection_method->value, 'currency' => $i->currency,
                        'subtotal' => CsvCell::amount((int) $i->subtotal, $i->currency), 'discount' => CsvCell::amount((int) $i->total_discount_amount, $i->currency),
                        'tax' => CsvCell::amount((int) $i->tax, $i->currency), 'total' => CsvCell::amount((int) $i->total, $i->currency),
                        'amount_paid' => CsvCell::amount((int) $i->amount_paid, $i->currency), 'amount_remaining' => CsvCell::amount((int) $i->amount_remaining, $i->currency),
                        'created' => CsvCell::date($i->created_at), 'due_date' => CsvCell::date($i->due_date), 'paid_at' => CsvCell::date($i->paid_at),
                    ];
                }

                return;

            case 'payments.itemized':
                foreach ($scope(Payment::query())->orderBy('id')->cursor() as $p) {
                    yield [
                        'payment' => $p->id, 'invoice' => $p->invoice_id, 'customer' => $p->customer_id, 'provider' => $p->provider,
                        'provider_reference' => $p->provider_reference, 'status' => $p->status->value, 'currency' => $p->currency,
                        'amount' => CsvCell::amount($p->amount, $p->currency), 'refunded' => CsvCell::amount((int) $p->refunded_amount, $p->currency),
                        'failure_code' => $p->failure_code, 'created' => CsvCell::date($p->created_at),
                    ];
                }

                return;

            case 'subscriptions.itemized':
                $counted = [SubscriptionStatus::Active, SubscriptionStatus::PastDue];

                foreach ($scope(Subscription::query()->with('items.price', 'discounts.coupon'))->lazyById(200) as $s) {
                    yield [
                        'subscription' => $s->id, 'customer' => $s->customer_id, 'status' => $s->status->value, 'currency' => $s->currency,
                        'collection_method' => $s->collection_method->value,
                        'mrr' => CsvCell::amount(in_array($s->status, $counted, true) ? $this->metrics->subscriptionMrr($s) : 0, $s->currency),
                        'start_date' => CsvCell::date($s->start_date), 'current_period_start' => CsvCell::date($s->current_period_start),
                        'current_period_end' => CsvCell::date($s->current_period_end), 'trial_end' => CsvCell::date($s->trial_end),
                        'cancel_at_period_end' => $s->cancel_at_period_end ? 'true' : 'false', 'canceled_at' => CsvCell::date($s->canceled_at),
                        'ended_at' => CsvCell::date($s->ended_at), 'created' => CsvCell::date($s->created_at),
                    ];
                }

                return;

            case 'customers.itemized':
                foreach ($scope(Customer::query(), true)->orderBy('id')->cursor() as $c) {
                    yield [
                        'customer' => $c->id, 'name' => $c->name, 'email' => $c->email, 'external_id' => $c->external_id, 'currency' => $c->currency,
                        'balance' => CsvCell::amount((int) $c->balance, $c->currency ?? 'usd'), 'delinquent' => $c->delinquent ? 'true' : 'false',
                        'tax_exempt' => $c->tax_exempt, 'country' => $c->address['country'] ?? null, 'created' => CsvCell::date($c->created_at),
                    ];
                }

                return;
        }
    }

    private function db(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s');
    }
}
