<?php

namespace App\Billing\Services;

use App\Models\WebhookEndpoint;

/**
 * Billing-Signature: t=<unix>,v1=<hex hmac_sha256("<t>.<body>", whsec_...)>[,v1=<previous secret>]
 */
class WebhookSigner
{
    public const TOLERANCE_SECONDS = 300;

    public function header(WebhookEndpoint $endpoint, string $body, int $timestamp): string
    {
        $secrets = [$endpoint->secret];

        if ($endpoint->previousSecretActive()) {
            $secrets[] = $endpoint->previous_secret;
        }

        $parts = ["t={$timestamp}"];

        foreach ($secrets as $secret) {
            $parts[] = 'v1='.hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
        }

        return implode(',', $parts);
    }

    /** Reference verifier, mirrors the snippets in docs/webhooks.md. */
    public function verify(string $header, string $body, string $secret, int $tolerance = self::TOLERANCE_SECONDS, ?int $now = null): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $item) {
            [$key, $value] = array_pad(explode('=', trim($item), 2), 2, '');

            if ($key === 't') {
                $timestamp = ctype_digit($value) ? (int) $value : null;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === [] || abs(($now ?? time()) - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$body}", $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public static function generateSecret(): string
    {
        return 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
