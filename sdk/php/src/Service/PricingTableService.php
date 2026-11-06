<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;

/** Pricing tables (read only; built in the dashboard). */
class PricingTableService extends AbstractService
{
    /**
     * GET /v1/pricing_tables/{pricingTable}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $pricingTable, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/pricing_tables/%s', $pricingTable), $params, $opts);
    }
}
