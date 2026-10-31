<?php

namespace BillingPlatform\Sdk\Service\Billing;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Billing meters. */
class MeterService extends AbstractService
{
    /**
     * GET /v1/billing/meters
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/billing/meters', $params, $opts);
    }

    /**
     * GET /v1/billing/meters/{meter}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $meter, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/billing/meters/%s', $meter), $params, $opts);
    }

    /**
     * POST /v1/billing/meters
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/billing/meters', $params, $opts);
    }

    /**
     * POST /v1/billing/meters/{meter}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $meter, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/meters/%s', $meter), $params, $opts);
    }

    /**
     * POST /v1/billing/meters/{meter}/deactivate
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function deactivate(string $meter, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/meters/%s/deactivate', $meter), $params, $opts);
    }

    /**
     * POST /v1/billing/meters/{meter}/reactivate
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function reactivate(string $meter, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/billing/meters/%s/reactivate', $meter), $params, $opts);
    }

    /**
     * GET /v1/billing/meters/{meter}/event_summaries
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allEventSummaries(string $meter, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/billing/meters/%s/event_summaries', $meter), $params, $opts);
    }
}
