<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Meter events (usage ingestion). */
class MeterEventService extends AbstractService
{
    /**
     * POST /v1/billing/meter_events
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing/meter_events', $params, $opts);
    }
}
