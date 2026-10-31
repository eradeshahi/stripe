<?php

namespace BillingPlatform\Sdk\Service;

use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\BillingObject;
use BillingPlatform\Sdk\Exception\ApiException;
use BillingPlatform\Sdk\ListObject;
use InvalidArgumentException;

abstract class AbstractService
{
    public function __construct(protected readonly BillingClient $client) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    protected function sendGet(string $path, array $params, array $opts): BillingObject
    {
        return $this->client->request('GET', $path, $params, $opts);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    protected function sendGetList(string $path, array $params, array $opts): ListObject
    {
        $list = $this->client->request('GET', $path, $params, $opts);

        return $list instanceof ListObject ? $list : throw new ApiException("Expected a list from {$path}.", 200);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    protected function sendPost(string $path, array $params, array $opts): BillingObject
    {
        return $this->client->request('POST', $path, $params, $opts);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    protected function sendDelete(string $path, array $params, array $opts): BillingObject
    {
        return $this->client->request('DELETE', $path, $params, $opts);
    }

    /** Fills the %s slots of a path template with url-encoded ids. */
    protected function path(string $template, string ...$ids): string
    {
        foreach ($ids as $id) {
            if ($id === '') {
                throw new InvalidArgumentException('An object id must not be empty.');
            }
        }

        return sprintf($template, ...array_map('rawurlencode', $ids));
    }
}
