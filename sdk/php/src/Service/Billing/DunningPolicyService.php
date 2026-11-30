<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Dunning policies: collection schedules per subscription or customer. */
class DunningPolicyService extends AbstractService
{
    /**
     * GET /v1/billing/dunning_policies
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/billing/dunning_policies', $params, $opts);
    }

    /**
     * GET /v1/billing/dunning_policies/{dunningPolicy}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $dunningPolicy, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/billing/dunning_policies/%s', $dunningPolicy), $params, $opts);
    }

    /**
     * POST /v1/billing/dunning_policies
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing/dunning_policies', $params, $opts);
    }

    /**
     * POST /v1/billing/dunning_policies/{dunningPolicy}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $dunningPolicy, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/dunning_policies/%s', $dunningPolicy), $params, $opts);
    }

    /**
     * DELETE /v1/billing/dunning_policies/{dunningPolicy}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $dunningPolicy, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/billing/dunning_policies/%s', $dunningPolicy), $params, $opts);
    }
}
