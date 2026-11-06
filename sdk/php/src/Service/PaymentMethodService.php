<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Saved payment methods. */
class PaymentMethodService extends AbstractService
{
    /**
     * GET /v1/payment_methods
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/payment_methods', $params, $opts);
    }

    /**
     * GET /v1/payment_methods/{paymentMethod}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $paymentMethod, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/payment_methods/%s', $paymentMethod), $params, $opts);
    }

    /**
     * POST /v1/payment_methods
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/payment_methods', $params, $opts);
    }

    /**
     * POST /v1/payment_methods/{paymentMethod}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $paymentMethod, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payment_methods/%s', $paymentMethod), $params, $opts);
    }

    /**
     * POST /v1/payment_methods/{paymentMethod}/attach
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function attach(string $paymentMethod, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payment_methods/%s/attach', $paymentMethod), $params, $opts);
    }

    /**
     * POST /v1/payment_methods/{paymentMethod}/detach
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function detach(string $paymentMethod, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payment_methods/%s/detach', $paymentMethod), $params, $opts);
    }
}
