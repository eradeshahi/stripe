<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Jobs\GenerateReportRun;
use App\Billing\Reports\CsvCell;
use App\Billing\Reports\ReportTypes;
use App\Models\ReportRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Stripe-style report runs, simplified: a queued job writes the CSV to the "reports" disk (one folder per account)
 * and the run moves from pending to succeeded or failed. Downloads use a signed URL that lives LINK_MINUTES.
 */
class ReportRunService
{
    public const LINK_MINUTES = 60;

    private const PARAMETERS = ['interval_start', 'interval_end', 'currency', 'columns'];

    public function __construct(
        private readonly EventRecorder $events,
        private readonly ReportingService $reports,
    ) {}

    /**
     * Without an interval the run covers everything up to now; monthly reports cover the last 12 months.
     *
     * @param  array<string, mixed>  $parameters
     */
    public function create(string $type, array $parameters): ReportRun
    {
        if (! ReportTypes::exists($type)) {
            throw BillingException::invalid("Invalid report_type ':type'.", 'report_type', replace: ['type' => $type]);
        }

        foreach (array_diff(array_keys($parameters), self::PARAMETERS) as $unknown) {
            throw BillingException::invalid('Received unknown parameter: parameters[:unknown].', "parameters[{$unknown}]", replace: ['unknown' => $unknown]);
        }

        $end = isset($parameters['interval_end']) ? CarbonImmutable::createFromTimestampUTC((int) $parameters['interval_end']) : CarbonImmutable::now()->utc();
        $start = isset($parameters['interval_start']) ? CarbonImmutable::createFromTimestampUTC((int) $parameters['interval_start']) : null;

        if ($start !== null && $start >= $end) {
            throw BillingException::invalid('interval_end must be after interval_start.', 'parameters[interval_end]');
        }

        if ($start === null && ReportTypes::isMonthly($type)) {
            $start = $end->startOfMonth()->subMonthsNoOverflow(11);
        }

        $columns = $parameters['columns'] ?? null;

        if ($columns !== null && (! is_array($columns) || $columns === [] || array_diff($columns, ReportTypes::columns($type)) !== [])) {
            throw BillingException::invalid('columns must be a non-empty list of columns of this report type: :columns.', 'parameters[columns]', replace: ['columns' => implode(', ', ReportTypes::columns($type))]);
        }

        $run = ReportRun::create([
            'report_type' => $type,
            'status' => ReportRun::PENDING,
            'parameters' => array_filter([
                'interval_start' => $start?->getTimestamp(),
                'interval_end' => $end->getTimestamp(),
                'currency' => isset($parameters['currency']) ? strtolower($parameters['currency']) : null,
                'columns' => $columns !== null ? array_values(array_unique($columns)) : null,
            ], fn ($value) => $value !== null),
        ]);

        GenerateReportRun::dispatch($run->id)->afterCommit();

        return $run;
    }

    /** Runs inside the account's context (see GenerateReportRun). Pending runs only; anything else is a repeat. */
    public function generate(string $id): void
    {
        $run = ReportRun::query()->find($id);

        if (! $run || $run->status !== ReportRun::PENDING) {
            return;
        }

        $stream = fopen('php://temp', 'w+b');

        try {
            $parameters = $run->parameters;
            $columns = $parameters['columns'] ?? ReportTypes::columns($run->report_type);
            $to = CarbonImmutable::createFromTimestampUTC($parameters['interval_end']);
            $from = isset($parameters['interval_start']) ? CarbonImmutable::createFromTimestampUTC($parameters['interval_start']) : null;

            fputcsv($stream, $columns, escape: '');

            foreach ($this->rows($run->report_type, $from, $to, $parameters['currency'] ?? null) as $row) {
                fputcsv($stream, array_map(fn (string $column) => CsvCell::safe($row[$column] ?? ''), $columns), escape: '');
            }

            $size = ftell($stream);
            rewind($stream);
            $path = $run->account_id.'/'.$run->id.'.csv';
            Storage::disk('reports')->writeStream($path, $stream) || throw new \RuntimeException("Could not write {$path}.");

            $this->finish($run, 'reporting.report_run.succeeded', [
                'status' => ReportRun::SUCCEEDED, 'file_path' => $path, 'filename' => $run->report_type.'-'.$run->id.'.csv',
                'file_size' => $size, 'succeeded_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
            $this->fail($run);
        } finally {
            is_resource($stream) && fclose($stream);
        }
    }

    public function fail(ReportRun $run): void
    {
        $this->finish($run, 'reporting.report_run.failed', [
            'status' => ReportRun::FAILED, 'error' => 'The report could not be generated. Try again, or contact support if it keeps failing.',
        ]);
    }

    /**
     * Leaves pending once: the conditional update lets only one of two racing workers (or a worker and its failed()
     * hook) record the event.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function finish(ReportRun $run, string $event, array $attributes): void
    {
        DB::transaction(function () use ($run, $event, $attributes): void {
            if (ReportRun::query()->whereKey($run->id)->where('status', ReportRun::PENDING)->update($attributes) !== 1) {
                return;
            }

            $run->refresh()->signedUrl = false;
            $this->events->record($event, $run);
        });
    }

    /** A fresh signed link; every retrieval of a succeeded run issues one. */
    public function downloadUrl(ReportRun $run): string
    {
        return URL::temporarySignedRoute('reports.download', now()->addMinutes(self::LINK_MINUTES), ['reportRun' => $run->id]);
    }

    /** @return iterable<array<string, string|int|bool|null>> */
    private function rows(string $type, ?CarbonImmutable $from, CarbonImmutable $to, ?string $currency): iterable
    {
        if ($type === 'revenue.monthly') {
            return array_map(fn (array $r) => $this->moneyRow($r, ['gross', 'refunds', 'credit_notes', 'net']), $this->reports->revenueByMonth($from, $to, $currency));
        }

        if ($type === 'mrr.monthly') {
            return array_map(fn (array $r) => $this->moneyRow($r, ['new', 'expansion', 'contraction', 'churn', 'reactivation', 'net_new', 'mrr']), $this->reports->mrrByMonth($from, $to, $currency));
        }

        return $this->reports->itemized($type, $from, $to, $currency);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $money
     * @return array<string, mixed>
     */
    private function moneyRow(array $row, array $money): array
    {
        foreach ($money as $column) {
            $row[$column] = CsvCell::amount($row[$column], $row['currency']);
        }

        return $row;
    }
}
