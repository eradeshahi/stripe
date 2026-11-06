<?php

namespace BillingPlatform\Sdk\Tests\Unit;

use BillingPlatform\Sdk\BillingClient;
use BillingPlatform\Sdk\Exception\ApiConnectionException;
use BillingPlatform\Sdk\Exception\ApiException;
use PHPUnit\Framework\TestCase;

/** The default curl transport against a real socket: `php -S` running tests/Support/echo-server.php. */
class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        $port = self::freePort();
        self::$baseUrl = "http://127.0.0.1:{$port}";
        self::$server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__).'/Support/echo-server.php'],
            [['pipe', 'r'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes,
        ) ?: null;

        for ($i = 0; $i < 100; $i++) {
            if ($socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    private function client(array $options = []): BillingClient
    {
        return new BillingClient('sk_test_curl', self::$baseUrl, $options + ['maxRetries' => 0]);
    }

    public function test_a_write_without_parameters_sends_an_empty_body_with_a_length(): void
    {
        $echo = $this->client()->invoices->finalize('in_1');

        $this->assertSame('POST', $echo->method);
        $this->assertSame('/v1/invoices/in_1/finalize', $echo->uri);
        $this->assertSame('0', (string) $echo->content_length);
        $this->assertSame('Bearer sk_test_curl', $echo->authorization);
        $this->assertNotNull($echo->idempotency_key);
        $this->assertSame('req_echo', $echo->getLastResponse()->requestId());
    }

    public function test_delete_carries_a_form_body_and_get_a_query_string(): void
    {
        $note = str_repeat('x', 1_100_000);
        $deleted = $this->client()->subscriptions->cancel('sub_1', ['invoice_now' => true, 'cancellation_details' => ['comment' => $note]]);

        $this->assertSame('DELETE', $deleted->method);
        $this->assertSame('application/x-www-form-urlencoded', $deleted->content_type);
        $this->assertNull($deleted->expect);
        parse_str($deleted->body, $sent);
        $this->assertSame(['invoice_now' => 'true', 'cancellation_details' => ['comment' => $note]], $sent);

        $listed = $this->client()->request('GET', '/v1/customers', ['limit' => 3, 'expand' => ['data.test_clock']]);
        $this->assertSame('GET', $listed->method);
        $this->assertSame('/v1/customers?limit=3&expand%5B0%5D=data.test_clock', $listed->uri);
        $this->assertSame('', $listed->body);
        $this->assertNull($listed->idempotency_key);
    }

    public function test_server_errors_are_retried_honouring_retry_after_then_raised(): void
    {
        $slept = [];
        $client = $this->client(['maxRetries' => 1, 'sleeper' => function (float $s) use (&$slept) {
            $slept[] = $s;
        }]);

        try {
            $client->request('GET', '/v1/customers', ['status' => 503, 'retry_after' => 2]);
            $this->fail('the 503 was not raised');
        } catch (ApiException $e) {
            $this->assertSame(503, $e->getHttpStatus());
            $this->assertSame('req_echo', $e->getRequestId());
        }

        $this->assertSame([2.0], $slept);
    }

    public function test_no_listener_is_a_connection_error(): void
    {
        $this->expectException(ApiConnectionException::class);

        (new BillingClient('sk_test_curl', 'http://127.0.0.1:'.self::freePort(), ['maxRetries' => 0, 'connectTimeout' => 2]))->customers->all();
    }
}
