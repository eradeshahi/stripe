<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Events. */
class EventService extends AbstractService
{
    /**
     * GET /v1/events
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/events', $params, $opts);
    }

    /**
     * GET /v1/events/{event}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $event, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/events/%s', $event), $params, $opts);
    }

    /**
     * POST /v1/events/{event}/resend
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function resend(string $event, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/events/%s/resend', $event), $params, $opts);
    }
}
