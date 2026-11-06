<?php

namespace BillingPlatform\Sdk\Service\Entitlements;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** A customer's active entitlements. */
class ActiveEntitlementService extends AbstractService
{
    /**
     * GET /v1/entitlements/active_entitlements
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/entitlements/active_entitlements', $params, $opts);
    }

    /**
     * GET /v1/entitlements/active_entitlements/{activeEntitlement}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $activeEntitlement, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/entitlements/active_entitlements/%s', $activeEntitlement), $params, $opts);
    }
}
