<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Coupons. */
class CouponService extends AbstractService
{
    /**
     * GET /v1/coupons
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/coupons', $params, $opts);
    }

    /**
     * GET /v1/coupons/{coupon}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $coupon, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/coupons/%s', $coupon), $params, $opts);
    }

    /**
     * POST /v1/coupons
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/coupons', $params, $opts);
    }

    /**
     * POST /v1/coupons/{coupon}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $coupon, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/coupons/%s', $coupon), $params, $opts);
    }

    /**
     * DELETE /v1/coupons/{coupon}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $coupon, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/coupons/%s', $coupon), $params, $opts);
    }
}
