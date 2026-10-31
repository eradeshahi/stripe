<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Prices. */
class PriceService extends AbstractService
{
    /**
     * GET /v1/prices
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/prices', $params, $opts);
    }

    /**
     * GET /v1/prices/search
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function search(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/prices/search', $params, $opts);
    }

    /**
     * GET /v1/prices/{price}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $price, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/prices/%s', $price), $params, $opts);
    }

    /**
     * POST /v1/prices
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/prices', $params, $opts);
    }

    /**
     * POST /v1/prices/{price}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $price, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/prices/%s', $price), $params, $opts);
    }
}
