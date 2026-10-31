<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Subscriptions. */
class SubscriptionService extends AbstractService
{
    /**
     * GET /v1/subscriptions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/subscriptions', $params, $opts);
    }

    /**
     * GET /v1/subscriptions/search
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function search(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/subscriptions/search', $params, $opts);
    }

    /**
     * GET /v1/subscriptions/{subscription}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $subscription, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/subscriptions/%s', $subscription), $params, $opts);
    }

    /**
     * POST /v1/subscriptions
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/subscriptions', $params, $opts);
    }

    /**
     * POST /v1/subscriptions/{subscription}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $subscription, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscriptions/%s', $subscription), $params, $opts);
    }

    /**
     * DELETE /v1/subscriptions/{subscription}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function cancel(string $subscription, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/subscriptions/%s', $subscription), $params, $opts);
    }

    /**
     * POST /v1/subscriptions/{subscription}/pause
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function pause(string $subscription, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscriptions/%s/pause', $subscription), $params, $opts);
    }

    /**
     * POST /v1/subscriptions/{subscription}/resume
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function resume(string $subscription, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscriptions/%s/resume', $subscription), $params, $opts);
    }

    /**
     * DELETE /v1/subscriptions/{subscription}/discount
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function deleteDiscount(string $subscription, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/subscriptions/%s/discount', $subscription), $params, $opts);
    }
}
