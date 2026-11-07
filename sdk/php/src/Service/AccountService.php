<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;

/** The authenticated merchant account (read only). */
class AccountService extends AbstractService
{
    /**
     * GET /v1/account
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet('/v1/account', $params, $opts);
    }
}
