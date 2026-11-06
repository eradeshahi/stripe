<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Invoice items. */
class InvoiceItemService extends AbstractService
{
    /**
     * GET /v1/invoiceitems
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/invoiceitems', $params, $opts);
    }

    /**
     * GET /v1/invoiceitems/{item}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/invoiceitems/%s', $item), $params, $opts);
    }

    /**
     * POST /v1/invoiceitems
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/invoiceitems', $params, $opts);
    }

    /**
     * POST /v1/invoiceitems/{item}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/invoiceitems/%s', $item), $params, $opts);
    }

    /**
     * DELETE /v1/invoiceitems/{item}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $item, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/invoiceitems/%s', $item), $params, $opts);
    }
}
