<?php

namespace BillingPlatform\Sdk\Service\Entitlements;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Entitlement features. */
class FeatureService extends AbstractService
{
    /**
     * GET /v1/entitlements/features
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/entitlements/features', $params, $opts);
    }

    /**
     * GET /v1/entitlements/features/{feature}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $feature, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/entitlements/features/%s', $feature), $params, $opts);
    }

    /**
     * POST /v1/entitlements/features
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/entitlements/features', $params, $opts);
    }

    /**
     * POST /v1/entitlements/features/{feature}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $feature, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/entitlements/features/%s', $feature), $params, $opts);
    }
}
