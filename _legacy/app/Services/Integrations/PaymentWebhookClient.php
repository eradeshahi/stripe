<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use JsonException;

final class PaymentWebhookClient
{
    public function __construct(private readonly HttpFactory $http)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function send(array $payload): Response
    {
        $request = $this->httpClient()->post(
            Config::get('services.payment.endpoint').'/invoices/pay',
            $payload,
        );

        if ($request->failed()) {
            Log::warning('Payment webhook failed', [
                'payload' => $payload,
                'status' => $request->status(),
                'body' => $request->json(),
            ]);
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function generateSignature(array $payload): string
    {
        $secret = Config::get('services.payment.webhook_secret');

        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            Log::error('Failed to encode payload for signature', [
                'error' => $exception->getMessage(),
            ]);

            $body = '';
        }

        return hash_hmac('sha256', $body, $secret ?? '');
    }

    private function httpClient(): PendingRequest
    {
        return $this->http->acceptJson()
            ->asJson()
            ->withHeaders([
                'X-Service' => 'subscription',
                'Authorization' => 'Bearer '.Config::get('services.payment.token'),
            ])
            ->timeout(10);
    }
}

