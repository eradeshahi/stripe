<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** A customer's credit balance summary. */
class CreditBalanceSummaryService extends AbstractService
{
    /**
     * GET /v1/billing/credit_balance_summary
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet('/v1/billing/credit_balance_summary', $params, $opts);
    }
}
