<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Usage corrections: finalized metered lines whose usage changed afterwards. */
class UsageCorrectionService extends AbstractService
{
    /**
     * GET /v1/billing/usage_corrections
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/billing/usage_corrections', $params, $opts);
    }

    /**
     * GET /v1/billing/usage_corrections/{usageCorrection}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $usageCorrection, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/billing/usage_corrections/%s', $usageCorrection), $params, $opts);
    }
}
