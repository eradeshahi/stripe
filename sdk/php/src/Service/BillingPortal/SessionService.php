<?php

namespace BillingPlatform\Sdk\Service\BillingPortal;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Customer portal sessions. */
class SessionService extends AbstractService
{
    /**
     * POST /v1/billing_portal/sessions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing_portal/sessions', $params, $opts);
    }
}
