<?php

namespace BillingPlatform\Sdk\Service\Tax;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Tax registrations. */
class RegistrationService extends AbstractService
{
    /**
     * GET /v1/tax/registrations
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/tax/registrations', $params, $opts);
    }

    /**
     * GET /v1/tax/registrations/{registration}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $registration, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/tax/registrations/%s', $registration), $params, $opts);
    }

    /**
     * POST /v1/tax/registrations
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/tax/registrations', $params, $opts);
    }

    /**
     * POST /v1/tax/registrations/{registration}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $registration, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/tax/registrations/%s', $registration), $params, $opts);
    }
}
