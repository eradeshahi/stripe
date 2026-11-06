<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Credit grants (promotional and prepaid credit). */
class CreditGrantService extends AbstractService
{
    /**
     * GET /v1/billing/credit_grants
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/billing/credit_grants', $params, $opts);
    }

    /**
     * GET /v1/billing/credit_grants/{creditGrant}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $creditGrant, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/billing/credit_grants/%s', $creditGrant), $params, $opts);
    }

    /**
     * POST /v1/billing/credit_grants
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing/credit_grants', $params, $opts);
    }

    /**
     * POST /v1/billing/credit_grants/{creditGrant}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $creditGrant, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/credit_grants/%s', $creditGrant), $params, $opts);
    }

    /**
     * POST /v1/billing/credit_grants/{creditGrant}/expire
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function expire(string $creditGrant, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/credit_grants/%s/expire', $creditGrant), $params, $opts);
    }

    /**
     * POST /v1/billing/credit_grants/{creditGrant}/void
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function voidGrant(string $creditGrant, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/credit_grants/%s/void', $creditGrant), $params, $opts);
    }
}
