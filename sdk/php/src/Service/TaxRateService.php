<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Tax rates. */
class TaxRateService extends AbstractService
{
    /**
     * GET /v1/tax_rates
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/tax_rates', $params, $opts);
    }

    /**
     * GET /v1/tax_rates/{taxRate}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $taxRate, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/tax_rates/%s', $taxRate), $params, $opts);
    }

    /**
     * POST /v1/tax_rates
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/tax_rates', $params, $opts);
    }

    /**
     * POST /v1/tax_rates/{taxRate}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $taxRate, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/tax_rates/%s', $taxRate), $params, $opts);
    }
}
