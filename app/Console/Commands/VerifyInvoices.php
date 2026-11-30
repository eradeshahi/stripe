<?php

namespace App\Console\Commands;

use App\Billing\Services\InvoiceVerifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('billing:invoices:verify {--invoice=* : Only these invoices} {--days=35 : Invoices finalized in the last N days}')]
#[Description('Replay finalized invoices (money math and metered usage) from what they stored and report every difference')]
class VerifyInvoices extends Command
{
    public function handle(InvoiceVerifier $verifier): int
    {
        $report = $verifier->run((int) $this->option('days'), (array) $this->option('invoice'));

        foreach ($report['issues'] as $invoice => $issues) {
            foreach ($issues as $issue) {
                $this->error("{$invoice}: {$issue}");
            }
        }

        $this->info("Replayed {$report['checked']} invoice(s): {$report['failed']} with differences, {$report['skipped']} not replayable (older rules or automatic tax).");

        return $report['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
