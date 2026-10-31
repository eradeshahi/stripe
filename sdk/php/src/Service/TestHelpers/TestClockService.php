<?php

namespace BillingPlatform\Sdk\Service\TestHelpers;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Test clocks (test mode only). */
class TestClockService extends AbstractService
{
    /**
     * GET /v1/test_helpers/test_clocks
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/test_helpers/test_clocks', $params, $opts);
    }

    /**
     * GET /v1/test_helpers/test_clocks/{clock}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $clock, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/test_helpers/test_clocks/%s', $clock), $params, $opts);
    }

    /**
     * POST /v1/test_helpers/test_clocks
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/test_helpers/test_clocks', $params, $opts);
    }

    /**
     * POST /v1/test_helpers/test_clocks/{clock}/advance
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function advance(string $clock, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/test_helpers/test_clocks/%s/advance', $clock), $params, $opts);
    }

    /**
     * DELETE /v1/test_helpers/test_clocks/{clock}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $clock, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/test_helpers/test_clocks/%s', $clock), $params, $opts);
    }
}
