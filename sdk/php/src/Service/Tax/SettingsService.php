<?php

namespace BillingPlatform\Sdk\Service\Tax;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Tax settings of the account and mode. */
class SettingsService extends AbstractService
{
    /**
     * GET /v1/tax/settings
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet('/v1/tax/settings', $params, $opts);
    }

    /**
     * POST /v1/tax/settings
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/tax/settings', $params, $opts);
    }
}
