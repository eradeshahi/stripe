<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Products. */
class ProductService extends AbstractService
{
    /**
     * GET /v1/products
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/products', $params, $opts);
    }

    /**
     * GET /v1/products/search
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function search(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/products/search', $params, $opts);
    }

    /**
     * GET /v1/products/{product}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $product, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/products/%s', $product), $params, $opts);
    }

    /**
     * POST /v1/products
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/products', $params, $opts);
    }

    /**
     * POST /v1/products/{product}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $product, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/products/%s', $product), $params, $opts);
    }

    /**
     * DELETE /v1/products/{product}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function delete(string $product, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/products/%s', $product), $params, $opts);
    }

    /**
     * GET /v1/products/{product}/features
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allFeatures(string $product, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/products/%s/features', $product), $params, $opts);
    }

    /**
     * GET /v1/products/{product}/features/{productFeature}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieveFeature(string $product, string $productFeature, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/products/%s/features/%s', $product, $productFeature), $params, $opts);
    }

    /**
     * POST /v1/products/{product}/features
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function createFeature(string $product, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/products/%s/features', $product), $params, $opts);
    }

    /**
     * DELETE /v1/products/{product}/features/{productFeature}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function deleteFeature(string $product, string $productFeature, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendDelete($this->path('/v1/products/%s/features/%s', $product, $productFeature), $params, $opts);
    }
}
