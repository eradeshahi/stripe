<?php

namespace Tests\Feature\Sdk;

use BillingPlatform\Sdk\Transport\HttpRequest;
use BillingPlatform\Sdk\Transport\HttpResponse;
use BillingPlatform\Sdk\Transport\TransportInterface;
use Tests\TestCase;

/** Runs SDK requests through the app's HTTP kernel (routing, middleware, idempotency) without a socket. */
final class KernelTransport implements TransportInterface
{
    public function __construct(private readonly TestCase $test) {}

    public function send(HttpRequest $request): HttpResponse
    {
        $parts = parse_url($request->url);
        $uri = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $server = [];

        foreach ($request->headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $value;
        }

        parse_str((string) $request->body, $params);

        $response = $this->test->call($request->method, $uri, $params, [], [], $server, $request->body);

        return new HttpResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent());
    }
}
