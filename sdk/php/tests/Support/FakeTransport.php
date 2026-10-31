<?php

namespace BillingPlatform\Sdk\Tests\Support;

use BillingPlatform\Sdk\Exception\ApiConnectionException;
use BillingPlatform\Sdk\Transport\HttpRequest;
use BillingPlatform\Sdk\Transport\HttpResponse;
use BillingPlatform\Sdk\Transport\TransportInterface;
use LogicException;

/** Replays queued answers (a response, an exception, or a callable taking the request) and records requests. */
final class FakeTransport implements TransportInterface
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|ApiConnectionException|callable(HttpRequest): HttpResponse> */
    private array $queue;

    /** @param  HttpResponse|ApiConnectionException|callable(HttpRequest): HttpResponse  ...$queue */
    public function __construct(HttpResponse|ApiConnectionException|callable ...$queue)
    {
        $this->queue = array_values($queue);
    }

    /** @param  array<string, mixed>  $body */
    public static function json(array $body, int $status = 200, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @param  array<string, string>  $headers */
    public static function error(int $status, string $type, ?string $code, string $message = 'boom', array $headers = []): HttpResponse
    {
        return self::json(['error' => array_filter(['type' => $type, 'code' => $code, 'message' => $message])], $status, $headers);
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $next = array_shift($this->queue) ?? throw new LogicException('FakeTransport has no answer queued.');

        if ($next instanceof ApiConnectionException) {
            throw $next;
        }

        return $next instanceof HttpResponse ? $next : $next($request);
    }

    public function last(): HttpRequest
    {
        return $this->requests[array_key_last($this->requests)];
    }
}
