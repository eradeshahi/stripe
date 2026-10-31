<?php

namespace App\Billing\Support;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The only code that talks to a customer's webhook URL. One request = one fresh DNS lookup, validated
 * and then pinned (CURLOPT_RESOLVE) so a second lookup can never swap in an internal address.
 */
class SafeWebhookTransport
{
    private const TOO_LARGE = 'Response body exceeded the size limit.';

    public function __construct(private readonly WebhookUrlGuard $guard) {}

    /** @param  array<string, string>  $headers */
    public function send(string $url, string $body, array $headers, bool $livemode): TransportResult
    {
        $started = hrtime(true);

        try {
            $target = $this->guard->resolve($url, $livemode);
        } catch (UnsafeWebhookDestination $e) {
            return new TransportResult(null, '', $e->reason, null, $this->elapsed($started), $url, $e->getMessage());
        }

        $headerStatus = null;

        try {
            // Always cURL: the stream handler would ignore CURLOPT_RESOLVE and resolve the host again (DNS rebinding).
            $response = Http::setHandler(new CurlHandler)
                ->withHeaders($headers)
                ->withOptions($this->requestOptions($target, $livemode) + [
                    'on_headers' => function (ResponseInterface $response) use (&$headerStatus): void {
                        $headerStatus = $response->getStatusCode();
                    },
                ])
                ->withBody($body, 'application/json')
                ->post($target['url']);
        } catch (Throwable $e) {
            // An oversized body only stops the download: the receiver's status line still decides the outcome.
            if ($headerStatus !== null && $this->tooLarge($e)) {
                return $this->result($headerStatus, '', $target, $started, $e->getMessage());
            }

            return new TransportResult(null, '', $this->classify($e), $target['ip'], $this->elapsed($started), $target['url'], $e->getMessage());
        }

        return $this->result($response->status(), $this->excerpt($response->body()), $target, $started);
    }

    /** @param  array{ip: string, host: string, port: int, scheme: string, url: string}  $target */
    private function result(int $status, string $excerpt, array $target, int $started, ?string $message = null): TransportResult
    {
        return new TransportResult(
            $status,
            $excerpt,
            match (true) {
                $status >= 200 && $status < 300 => null,
                $status >= 300 && $status < 400 => 'redirect',
                $status >= 400 && $status < 500 => 'http_4xx',
                default => 'http_5xx',
            },
            $target['ip'],
            $this->elapsed($started),
            $target['url'],
            $message,
        );
    }

    private function tooLarge(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e->getMessage() === self::TOO_LARGE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{ip: string, host: string, port: int, scheme: string}  $target
     * @return array<string, mixed>
     */
    public function requestOptions(array $target, bool $livemode): array
    {
        $ip = str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'];

        $max = (int) config('billing.webhooks.max_response_bytes');

        return [
            'allow_redirects' => false,
            'verify' => true,
            'proxy' => '',
            'protocols' => $livemode ? ['https'] : ['http', 'https'],
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            'timeout' => (int) config('billing.webhooks.timeout'),
            'connect_timeout' => (int) config('billing.webhooks.connect_timeout'),
            'progress' => function (int $total, int $downloaded) use ($max): void {
                if ($downloaded > $max || $total > $max) {
                    throw new \RuntimeException(self::TOO_LARGE);
                }
            },
            'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"]],
        ];
    }

    private function classify(Throwable $e): string
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'cURL error 28') || stripos($message, 'timed out') !== false => 'timeout',
            (bool) preg_match('/cURL error (35|51|53|54|58|59|60|64|66|77|80|82|83|90|91)\b/', $message) || stripos($message, 'ssl') !== false => 'tls',
            default => 'connect',
        };
    }

    private function excerpt(string $body): string
    {
        return mb_scrub(substr($body, 0, (int) config('billing.webhooks.stored_response_bytes')));
    }

    private function elapsed(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1e6);
    }
}
