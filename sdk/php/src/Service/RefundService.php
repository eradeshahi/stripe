<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Refunds recorded against a payment. */
class RefundService extends AbstractService
{
    /**
     * GET /v1/payments/{payment}/refunds
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(string $payment, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/payments/%s/refunds', $payment), $params, $opts);
    }

    /**
     * GET /v1/payments/{payment}/refunds/{refund}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $payment, string $refund, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/payments/%s/refunds/%s', $payment, $refund), $params, $opts);
    }

    /**
     * POST /v1/payments/{payment}/refunds
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(string $payment, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payments/%s/refunds', $payment), $params, $opts);
    }

    /**
     * POST /v1/payments/{payment}/refunds/{refund}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $payment, string $refund, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payments/%s/refunds/%s', $payment, $refund), $params, $opts);
    }
}
