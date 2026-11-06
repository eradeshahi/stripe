<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Subscription schedules. */
class SubscriptionScheduleService extends AbstractService
{
    /**
     * GET /v1/subscription_schedules
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/subscription_schedules', $params, $opts);
    }

    /**
     * GET /v1/subscription_schedules/{schedule}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $schedule, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/subscription_schedules/%s', $schedule), $params, $opts);
    }

    /**
     * POST /v1/subscription_schedules
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/subscription_schedules', $params, $opts);
    }

    /**
     * POST /v1/subscription_schedules/{schedule}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $schedule, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscription_schedules/%s', $schedule), $params, $opts);
    }

    /**
     * POST /v1/subscription_schedules/{schedule}/release
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function release(string $schedule, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscription_schedules/%s/release', $schedule), $params, $opts);
    }

    /**
     * POST /v1/subscription_schedules/{schedule}/cancel
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function cancel(string $schedule, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscription_schedules/%s/cancel', $schedule), $params, $opts);
    }
}
