<?php

namespace BillingPlatform\Sdk\Service\Reporting;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Report runs (CSV reports). */
class ReportRunService extends AbstractService
{
    /**
     * GET /v1/reporting/report_runs
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/reporting/report_runs', $params, $opts);
    }

    /**
     * GET /v1/reporting/report_runs/{reportRun}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $reportRun, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/reporting/report_runs/%s', $reportRun), $params, $opts);
    }

    /**
     * POST /v1/reporting/report_runs
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/reporting/report_runs', $params, $opts);
    }
}
