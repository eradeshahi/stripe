<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Payments (customer-present collection through a provider). */
class PaymentService extends AbstractService
{
    /**
     * GET /v1/payments
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/payments', $params, $opts);
    }

    /**
     * GET /v1/payments/{payment}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $payment, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/payments/%s', $payment), $params, $opts);
    }

    /**
     * POST /v1/payments
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/payments', $params, $opts);
    }
}
