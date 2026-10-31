<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Promotion codes. */
class PromotionCodeService extends AbstractService
{
    /**
     * GET /v1/promotion_codes
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/promotion_codes', $params, $opts);
    }

    /**
     * GET /v1/promotion_codes/{promotionCode}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $promotionCode, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/promotion_codes/%s', $promotionCode), $params, $opts);
    }

    /**
     * POST /v1/promotion_codes
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/promotion_codes', $params, $opts);
    }

    /**
     * POST /v1/promotion_codes/{promotionCode}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $promotionCode, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/promotion_codes/%s', $promotionCode), $params, $opts);
    }
}
