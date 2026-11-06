<?php

namespace BillingPlatform\Sdk\Service\BillingPortal;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Customer portal configurations. */
class ConfigurationService extends AbstractService
{
    /**
     * GET /v1/billing_portal/configurations
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/billing_portal/configurations', $params, $opts);
    }

    /**
     * GET /v1/billing_portal/configurations/{configuration}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $configuration, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/billing_portal/configurations/%s', $configuration), $params, $opts);
    }

    /**
     * POST /v1/billing_portal/configurations
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing_portal/configurations', $params, $opts);
    }

    /**
     * POST /v1/billing_portal/configurations/{configuration}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $configuration, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing_portal/configurations/%s', $configuration), $params, $opts);
    }
}
