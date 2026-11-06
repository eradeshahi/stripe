<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Meter event adjustments (cancel a recorded event). */
class MeterEventAdjustmentService extends AbstractService
{
    /**
     * POST /v1/billing/meter_event_adjustments
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing/meter_event_adjustments', $params, $opts);
    }
}
