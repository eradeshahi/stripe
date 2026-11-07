<?php

namespace Tests\Feature\Reports;

use App\Billing\Payments\RefundRecorder;
use App\Billing\Services\CreditNoteService;
use App\Billing\Services\InvoiceService;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use Carbon\CarbonImmutable;
use Tests\TestCase;

abstract class ReportsTestCase extends TestCase
{
    protected Customer $ada;

    protected Customer $bob;

    /** Pays a fresh subscription's first invoice at the current (possibly traveled) time. */
    protected function paidInvoice(Customer $customer, int $amount, string $currency = 'usd'): Invoice
    {
        $subscription = $this->makeSubscription($customer, $this->makePrice(['unit_amount' => $amount, 'currency' => $currency]));
        $invoice = $subscription->latestInvoice->fresh();

        return app(InvoiceService::class)->recordPayment($invoice, ['reference' => 'ref_'.uniqid()]);
    }

    /**
     * Jan 2026: ada pays 10.00 and bob 25.00 (usd), cy 7.00 (eur).
     * Feb 2026: ada pays 40.00, then 5.00 of it is refunded and 3.00 credited back through a post-payment credit note.
     */
    protected function seedRevenue(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-10 12:00'));
        $this->ada = $this->makeCustomer(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $this->bob = $this->makeCustomer(['name' => 'Bob Babbage', 'email' => 'bob@example.com']);
        $this->paidInvoice($this->ada, 1000);
        $this->paidInvoice($this->makeCustomer(['email' => 'cy@example.com']), 700, 'eur');
        $this->travelTo(CarbonImmutable::parse('2026-01-20 12:00'));
        $this->paidInvoice($this->bob, 2500);

        $this->travelTo(CarbonImmutable::parse('2026-02-05 12:00'));
        $big = $this->makeSubscription($this->ada, $this->makePrice(['unit_amount' => 4000]))->latestInvoice->fresh();
        $payment = Payment::create([
            'invoice_id' => $big->id, 'customer_id' => $this->ada->id, 'provider' => 'fake', 'provider_reference' => 'prov_big',
            'amount' => 4000, 'currency' => 'usd', 'status' => 'succeeded',
        ]);
        $big = app(InvoiceService::class)->markPaid($big, $payment);
        $this->travelTo(CarbonImmutable::parse('2026-02-08 12:00'));
        app(RefundRecorder::class)->record($payment, ['reference' => 're_ext_1', 'amount' => 500]);
        $this->travelTo(CarbonImmutable::parse('2026-02-12 12:00'));
        app(CreditNoteService::class)->create($big->fresh(), ['amount' => 300, 'out_of_band_amount' => 300]);

        $this->travelTo(CarbonImmutable::parse('2026-03-15 12:00'));
    }

    /** @return list<array<string, string>> CSV rows keyed by header */
    protected function csvRows(string $csv): array
    {
        $lines = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim($csv)));
        $header = array_shift($lines);

        return array_map(fn (array $line) => array_combine($header, $line), $lines);
    }
}
