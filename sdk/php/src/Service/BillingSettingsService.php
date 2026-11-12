<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;

/** Renewal, dunning and customer email settings, including `renewal_reminder_days` (one object per account and mode). */
class BillingSettingsService extends AbstractService
{
    /**
     * GET /v1/billing_settings
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet('/v1/billing_settings', $params, $opts);
    }

    /**
     * POST /v1/billing_settings
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing_settings', $params, $opts);
    }
}
