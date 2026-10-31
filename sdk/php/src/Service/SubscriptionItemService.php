<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Subscription items and their usage records. */
class SubscriptionItemService extends AbstractService
{
    /**
     * GET /v1/subscription_items
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/subscription_items', $params, $opts);
    }

    /**
     * GET /v1/subscription_items/{item}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/subscription_items/%s', $item), $params, $opts);
    }

    /**
     * POST /v1/subscription_items
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/subscription_items', $params, $opts);
    }

    /**
     * POST /v1/subscription_items/{item}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscription_items/%s', $item), $params, $opts);
    }

    /**
     * DELETE /v1/subscription_items/{item}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/subscription_items/%s', $item), $params, $opts);
    }

    /**
     * POST /v1/subscription_items/{item}/usage_records
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function createUsageRecord(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/subscription_items/%s/usage_records', $item), $params, $opts);
    }

    /**
     * GET /v1/subscription_items/{item}/usage_record_summaries
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allUsageRecordSummaries(string $item, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/subscription_items/%s/usage_record_summaries', $item), $params, $opts);
    }
}
