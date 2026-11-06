<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\ListObject;

/** Quotes. */
class QuoteService extends AbstractService
{
    /**
     * GET /v1/quotes
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function all(array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList('/v1/quotes', $params, $opts);
    }

    /**
     * GET /v1/quotes/{quote}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function retrieve(string $quote, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendGet($this->path('/v1/quotes/%s', $quote), $params, $opts);
    }

    /**
     * POST /v1/quotes
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function create(array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost('/v1/quotes', $params, $opts);
    }

    /**
     * POST /v1/quotes/{quote}
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function update(string $quote, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/quotes/%s', $quote), $params, $opts);
    }

    /**
     * POST /v1/quotes/{quote}/finalize
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function finalizeQuote(string $quote, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/quotes/%s/finalize', $quote), $params, $opts);
    }

    /**
     * POST /v1/quotes/{quote}/accept
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function accept(string $quote, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/quotes/%s/accept', $quote), $params, $opts);
    }

    /**
     * POST /v1/quotes/{quote}/cancel
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function cancel(string $quote, array $params = [], array $opts = []): BillingObject
    {
        return $this->sendPost($this->path('/v1/quotes/%s/cancel', $quote), $params, $opts);
    }

    /**
     * GET /v1/quotes/{quote}/line_items
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allLineItems(string $quote, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/quotes/%s/line_items', $quote), $params, $opts);
    }

    /**
     * GET /v1/quotes/{quote}/computed_upfront_line_items
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function allComputedUpfrontLineItems(string $quote, array $params = [], array $opts = []): ListObject
    {
        return $this->sendGetList($this->path('/v1/quotes/%s/computed_upfront_line_items', $quote), $params, $opts);
    }

    /**
     * GET /v1/quotes/{quote}/pdf: the PDF bytes of a finalized quote.
     *
     * @param  array<string, mixed>  $opts
     */
    public function pdf(string $quote, array $opts = []): string
    {
        return $this->client->requestRaw($this->path('/v1/quotes/%s/pdf', $quote), [], $opts);
    }
}
