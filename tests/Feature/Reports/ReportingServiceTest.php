<?php

namespace Tests\Feature\Reports;

use App\Billing\Payments\RefundRecorder;
use App\Billing\Services\CreditNoteService;
use App\Billing\Services\EventRecorder;
use App\Billing\Services\ReportingService;
use App\Billing\Services\SubscriptionService;
use App\Models\Invoice;
use App\Models\Payment;
use Carbon\CarbonImmutable;

class ReportingServiceTest extends ReportsTestCase
{
    private function reports(): ReportingService
    {
        return app(ReportingService::class);
    }

    private function at(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC');
    }

    public function test_revenue_is_net_of_refunds_and_credit_notes_per_month_and_currency(): void
    {
        $this->seedRevenue();

        $rows = collect($this->reports()->revenueByMonth($this->at('2026-01-01'), $this->at('2026-03-01')))
            ->keyBy(fn (array $row) => $row['month'].'/'.$row['currency']);

        $this->assertSame(['invoices_paid' => 2, 'gross' => 3500, 'refunds' => 0, 'credit_notes' => 0, 'net' => 3500], collect($rows['2026-01/usd'])->except(['month', 'currency'])->all());
        $this->assertSame(700, $rows['2026-01/eur']['net']);
        $this->assertSame(['invoices_paid' => 1, 'gross' => 4000, 'refunds' => 500, 'credit_notes' => 300, 'net' => 3200], collect($rows['2026-02/usd'])->except(['month', 'currency'])->all());
        $this->assertCount(3, $rows);

        $this->assertSame(['2026-02/usd'], collect($this->reports()->revenueByMonth($this->at('2026-02-01'), $this->at('2026-02-28'), 'USD'))
            ->map(fn (array $row) => $row['month'].'/'.$row['currency'])->all());
    }

    public function test_revenue_ignores_other_accounts_and_modes_and_counts_a_refund_named_by_a_credit_note_once(): void
    {
        $this->seedRevenue();
        $this->inMode(true, fn () => $this->paidInvoice($this->makeCustomer(), 9900));
        $this->inMode(false, fn () => $this->paidInvoice($this->makeCustomer(), 9900), $this->createAccount('Rival'));

        $big = Invoice::query()->where('amount_paid', 4000)->firstOrFail();
        $payment = Payment::query()->where('invoice_id', $big->id)->firstOrFail();
        $this->travelTo($this->at('2026-02-20 10:00'));
        app(RefundRecorder::class)->record($payment, ['reference' => 're_ext_2', 'amount' => 200]);
        app(CreditNoteService::class)->create($big->fresh(), ['amount' => 200, 'refund_amount' => 200, 'refund_reference' => 're_ext_2']);
        $byId = app(RefundRecorder::class)->record($payment, ['reference' => 're_ext_3', 'amount' => 100]);
        app(CreditNoteService::class)->create($big->fresh(), ['amount' => 100, 'refunds' => [['refund' => $byId->id, 'amount_refunded' => 100]]]);

        $feb = collect($this->reports()->revenueByMonth($this->at('2026-02-01'), $this->at('2026-02-28')))->firstWhere('currency', 'usd');

        $this->assertSame([500, 600, 2900], [$feb['refunds'], $feb['credit_notes'], $feb['net']]);
        $this->assertSame(3500, collect($this->reports()->revenueByMonth($this->at('2026-01-01'), $this->at('2026-01-31'), 'usd'))->sum('net'));
    }

    public function test_refunds_of_money_that_never_reached_the_ledger_leave_revenue_alone(): void
    {
        $this->seedRevenue();
        $big = Invoice::query()->where('amount_paid', 4000)->firstOrFail();
        // A second payment collected for the already paid invoice (payment.requires_refund), refunded in full.
        $extra = Payment::create([
            'invoice_id' => $big->id, 'customer_id' => $big->customer_id, 'provider' => 'fake', 'provider_reference' => 'prov_twice',
            'amount' => 4000, 'currency' => 'usd', 'status' => 'succeeded', 'requires_refund_at' => now(),
        ]);
        $this->travelTo($this->at('2026-02-20 10:00'));
        app(RefundRecorder::class)->record($extra, ['reference' => 're_extra', 'amount' => 4000]);

        $feb = collect($this->reports()->revenueByMonth($this->at('2026-02-01'), $this->at('2026-02-28')))->firstWhere('currency', 'usd');

        $this->assertSame([4000, 500, 300, 3200], [$feb['gross'], $feb['refunds'], $feb['credit_notes'], $feb['net']]);
    }

    public function test_balance_credit_of_a_credit_note_lowers_revenue_once_when_a_later_invoice_consumes_it(): void
    {
        $this->travelTo($this->at('2026-01-10 12:00'));
        $customer = $this->makeCustomer();
        $first = $this->paidInvoice($customer, 10000);
        $this->travelTo($this->at('2026-01-15 12:00'));
        app(CreditNoteService::class)->create($first->fresh(), ['amount' => 3000, 'credit_amount' => 2000, 'out_of_band_amount' => 1000]);
        $this->travelTo($this->at('2026-02-05 12:00'));
        $second = $this->paidInvoice($customer, 10000);
        $net = fn (string $from, string $to) => collect($this->reports()->revenueByMonth($this->at($from), $this->at($to), 'usd'))
            ->map(fn (array $row) => [$row['month'], $row['gross'], $row['credit_notes'], $row['net']])->all();

        // Cash in: 10000 + 8000; returned out of band: 1000. The 2000 credit shows up as the 2000 the second invoice did not collect.
        $this->assertSame([-2000, 8000], [$second->starting_balance, $second->amount_paid]);
        $this->assertSame([['2026-01', 10000, 1000, 9000], ['2026-02', 8000, 0, 8000]], $net('2026-01-01', '2026-02-28'));
        $this->assertSame(0, $customer->fresh()->balance);
    }

    public function test_top_customers_rank_by_net_revenue(): void
    {
        $this->seedRevenue();

        $top = $this->reports()->topCustomers($this->at('2026-01-01'), $this->at('2026-03-01'), 'usd');

        $this->assertSame([$this->ada->id, $this->bob->id], array_column($top, 'customer'));
        $this->assertSame([4200, 2500], array_column($top, 'net'));
        $this->assertSame(['Ada Lovelace', 5000, 500, 300], [$top[0]['name'], $top[0]['gross'], $top[0]['refunds'], $top[0]['credit_notes']]);
        $this->assertCount(1, $this->reports()->topCustomers($this->at('2026-01-01'), $this->at('2026-03-01'), 'usd', limit: 1));
    }

    public function test_mrr_movements_and_subscription_statuses_are_replayed_from_events(): void
    {
        $subscriptions = app(SubscriptionService::class);
        $price = fn (int $amount) => $this->makePrice(['unit_amount' => $amount]);
        $ada = $this->makeCustomer(['email' => 'ada@example.com']);

        $this->travelTo($this->at('2026-08-10 12:00'));
        $first = $this->makeSubscription($ada, $price(2000));
        $this->travelTo($this->at('2026-09-10 12:00'));
        $this->makeSubscription($this->makeCustomer(['email' => 'bob@example.com']), $price(3000));
        $subscriptions->update($first, ['items' => [['id' => $first->items->first()->id, 'quantity' => 2]], 'proration_behavior' => 'none']);
        $this->travelTo($this->at('2026-10-20 12:00'));
        $this->makeSubscription($this->makeCustomer(['email' => 'cy@example.com']), $price(1000));
        $subscriptions->cancel($first);
        $this->travelTo($this->at('2026-11-05 12:00'));
        $this->makeSubscription($ada, $price(1500));

        $mrr = collect($this->reports()->mrrByMonth($this->at('2026-08-01'), $this->at('2026-11-30'), 'usd'))->keyBy('month');

        $this->assertSame([2000, 0, 0, 0, 0, 2000], [$mrr['2026-08']['new'], $mrr['2026-08']['expansion'], $mrr['2026-08']['churn'], $mrr['2026-08']['contraction'], $mrr['2026-08']['reactivation'], $mrr['2026-08']['mrr']]);
        $this->assertSame([3000, 2000, 7000], [$mrr['2026-09']['new'], $mrr['2026-09']['expansion'], $mrr['2026-09']['mrr']]);
        $this->assertSame([1000, 4000, -3000, 4000], [$mrr['2026-10']['new'], $mrr['2026-10']['churn'], $mrr['2026-10']['net_new'], $mrr['2026-10']['mrr']]);
        $this->assertSame([1500, 1500, 5500], [$mrr['2026-11']['reactivation'], $mrr['2026-11']['net_new'], $mrr['2026-11']['mrr']]);
        $this->assertSame(3, collect($this->reports()->mrrByMonth($this->at('2026-09-01'), $this->at('2026-11-30'), 'usd'))->count());
        $this->assertSame(4000, collect($this->reports()->mrrByMonth($this->at('2026-10-01'), $this->at('2026-10-31'), 'usd'))->first()['mrr']);

        $statuses = collect($this->reports()->subscriptionsByStatus($this->at('2026-08-01'), $this->at('2026-11-30'), 'usd'))->keyBy('month');

        $this->assertSame([1, 0], [$statuses['2026-08']['statuses']['active'], $statuses['2026-08']['statuses']['canceled']]);
        $this->assertSame(2, $statuses['2026-09']['statuses']['active']);
        $this->assertSame([2, 1, 3], [$statuses['2026-10']['statuses']['active'], $statuses['2026-10']['statuses']['canceled'], $statuses['2026-10']['total']]);
        $this->assertSame([3, 1], [$statuses['2026-11']['statuses']['active'], $statuses['2026-11']['statuses']['canceled']]);
    }

    public function test_failed_payments_group_dunning_outcomes_and_compute_the_recovery_rate(): void
    {
        $this->travelTo($this->at('2026-10-03 12:00'));
        $customer = $this->makeCustomer();
        $invoice = fn (array $attributes) => Invoice::create($attributes + [
            'customer_id' => $customer->id, 'billing_reason' => 'subscription_cycle', 'collection_method' => 'charge_automatically',
            'currency' => 'usd', 'total' => 1000, 'amount_due' => 1000, 'amount_remaining' => 1000, 'dunning_started_at' => now(),
        ]);
        $canceledSubscription = $this->makeSubscription($customer);
        $canceledSubscription->update(['status' => 'canceled', 'cancellation_details' => ['reason' => 'payment_failed']]);

        $recovered = $invoice(['status' => 'paid', 'amount_paid' => 1000, 'amount_remaining' => 0]);
        $invoice(['status' => 'open', 'dunning_ended_at' => now(), 'subscription_id' => $canceledSubscription->id]);
        $invoice(['status' => 'uncollectible', 'dunning_ended_at' => now()]);
        $invoice(['status' => 'open']);
        $invoice(['status' => 'open', 'dunning_ended_at' => now()]);
        $invoice(['status' => 'paid', 'dunning_started_at' => $this->at('2026-09-02'), 'amount_paid' => 1000]);
        $invoice(['status' => 'open', 'currency' => 'eur']);

        foreach (range(1, 3) as $i) {
            app(EventRecorder::class)->record('invoice.payment_failed', $recovered);
        }

        $rows = collect($this->reports()->failedPayments($this->at('2026-09-01'), $this->at('2026-10-31'), 'usd'))->keyBy('month');
        $october = $rows['2026-10'];

        $this->assertSame([3, 5, 5000], [$october['failed_attempts'], $october['invoices'], $october['amount']]);
        $this->assertSame([1, 1, 1, 1, 1], [$october['recovered'], $october['canceled'], $october['uncollectible'], $october['unpaid'], $october['in_progress']]);
        $this->assertSame([1000, 25.0], [$october['recovered_amount'], $october['recovery_rate']]);
        $this->assertSame([1, 100.0], [$rows['2026-09']['invoices'], $rows['2026-09']['recovery_rate']]);
    }
}
