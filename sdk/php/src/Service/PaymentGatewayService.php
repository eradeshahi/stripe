<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Your own payment gateway connections. Credentials are write-only: responses carry masked hints. */
class PaymentGatewayService extends AbstractService
{
    /**
     * GET /v1/payment_gateways/drivers
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function drivers(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/payment_gateways/drivers', $params, $opts);
    }

    /**
     * GET /v1/payment_gateways
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/payment_gateways', $params, $opts);
    }

    /**
     * GET /v1/payment_gateways/{paymentGateway}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $paymentGateway, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/payment_gateways/%s', $paymentGateway), $params, $opts);
    }

    /**
     * POST /v1/payment_gateways
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/payment_gateways', $params, $opts);
    }

    /**
     * POST /v1/payment_gateways/{paymentGateway}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $paymentGateway, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payment_gateways/%s', $paymentGateway), $params, $opts);
    }

    /**
     * POST /v1/payment_gateways/{paymentGateway}/register_webhook
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function registerWebhook(string $paymentGateway, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payment_gateways/%s/register_webhook', $paymentGateway), $params, $opts);
    }

    /**
     * DELETE /v1/payment_gateways/{paymentGateway}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $paymentGateway, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/payment_gateways/%s', $paymentGateway), $params, $opts);
    }
}
