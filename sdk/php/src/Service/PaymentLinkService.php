<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Payment links. */
class PaymentLinkService extends AbstractService
{
    /**
     * GET /v1/payment_links
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/payment_links', $params, $opts);
    }

    /**
     * GET /v1/payment_links/{paymentLink}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $paymentLink, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/payment_links/%s', $paymentLink), $params, $opts);
    }

    /**
     * POST /v1/payment_links
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/payment_links', $params, $opts);
    }

    /**
     * POST /v1/payment_links/{paymentLink}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $paymentLink, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/payment_links/%s', $paymentLink), $params, $opts);
    }

    /**
     * GET /v1/payment_links/{paymentLink}/line_items
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allLineItems(string $paymentLink, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/payment_links/%s/line_items', $paymentLink), $params, $opts);
    }
}
