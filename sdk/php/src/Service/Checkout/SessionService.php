<?php

namespace BillingPlatform\Sdk\Service\Checkout;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;
use BillingPlatform\Sdk\Service\AbstractService;

/** Checkout sessions. */
class SessionService extends AbstractService
{
    /**
     * GET /v1/checkout/sessions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/checkout/sessions', $params, $opts);
    }

    /**
     * GET /v1/checkout/sessions/{session}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $session, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/checkout/sessions/%s', $session), $params, $opts);
    }

    /**
     * POST /v1/checkout/sessions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/checkout/sessions', $params, $opts);
    }

    /**
     * POST /v1/checkout/sessions/{session}/expire
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function expire(string $session, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/checkout/sessions/%s/expire', $session), $params, $opts);
    }

    /**
     * GET /v1/checkout/sessions/{session}/line_items
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allLineItems(string $session, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/checkout/sessions/%s/line_items', $session), $params, $opts);
    }
}
