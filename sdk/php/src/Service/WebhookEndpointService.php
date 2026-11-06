<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Webhook endpoints and their deliveries. */
class WebhookEndpointService extends AbstractService
{
    /**
     * GET /v1/webhook_endpoints
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/webhook_endpoints', $params, $opts);
    }

    /**
     * GET /v1/webhook_endpoints/{endpoint}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $endpoint, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/webhook_endpoints/%s', $endpoint), $params, $opts);
    }

    /**
     * POST /v1/webhook_endpoints
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/webhook_endpoints', $params, $opts);
    }

    /**
     * POST /v1/webhook_endpoints/{endpoint}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $endpoint, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/webhook_endpoints/%s', $endpoint), $params, $opts);
    }

    /**
     * DELETE /v1/webhook_endpoints/{endpoint}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $endpoint, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/webhook_endpoints/%s', $endpoint), $params, $opts);
    }

    /**
     * POST /v1/webhook_endpoints/{endpoint}/rotate_secret
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function rotateSecret(string $endpoint, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/webhook_endpoints/%s/rotate_secret', $endpoint), $params, $opts);
    }

    /**
     * POST /v1/webhook_endpoints/{endpoint}/test
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function test(string $endpoint, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/webhook_endpoints/%s/test', $endpoint), $params, $opts);
    }

    /**
     * GET /v1/webhook_endpoints/{endpoint}/deliveries
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allDeliveries(string $endpoint, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/webhook_endpoints/%s/deliveries', $endpoint), $params, $opts);
    }

    /**
     * GET /v1/webhook_deliveries/{delivery}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieveDelivery(string $delivery, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/webhook_deliveries/%s', $delivery), $params, $opts);
    }

    /**
     * POST /v1/webhook_deliveries/{delivery}/resend
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function resendDelivery(string $delivery, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/webhook_deliveries/%s/resend', $delivery), $params, $opts);
    }
}
