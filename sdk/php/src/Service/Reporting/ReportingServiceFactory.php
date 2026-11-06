<?php

namespace BillingPlatform\Sdk\Service\Reporting;

use BillingPlatform\Sdk\Service\AbstractServiceFactory;

/**
 * @property-read ReportRunService $reportRuns
 */
class ReportingServiceFactory extends AbstractServiceFactory
{
    protected array $classMap = [
        'reportRuns' => ReportRunService::class,
    ];
}
