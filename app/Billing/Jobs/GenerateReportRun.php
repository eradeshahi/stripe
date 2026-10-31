<?php

namespace App\Billing\Jobs;

use App\Billing\Services\ReportRunService;
use App\Billing\Support\BillingContext;
use App\Models\Account;
use App\Models\ReportRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Takes the account and mode from the run row, never from the dispatching request. */
class GenerateReportRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly string $reportRunId) {}

    public function handle(ReportRunService $service, BillingContext $context): void
    {
        $this->inContext($context, fn () => $service->generate($this->reportRunId));
    }

    /** The worker was killed or timed out: the run must not stay pending forever. */
    public function failed(Throwable $e): void
    {
        $this->inContext(app(BillingContext::class), function (): void {
            $run = ReportRun::query()->find($this->reportRunId);
            $run && app(ReportRunService::class)->fail($run);
        });
    }

    private function inContext(BillingContext $context, callable $fn): void
    {
        $run = ReportRun::withoutGlobalScopes()->find($this->reportRunId);
        $account = $run ? Account::query()->find($run->account_id) : null;

        $account && $context->runAs($account, (bool) $run->livemode, $fn);
    }
}
